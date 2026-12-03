<?php

namespace App\Application\UseCases\Orchid;

use App\Domain\ValueObjects\OrchidPlant;
use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Models\Plant;
use App\Infrastructure\Models\WorkLog;
use App\Infrastructure\Repositories\OrchidFertilizingLogs;
use App\Infrastructure\Repositories\OrchidRepottingLogs;
use App\Support\JapanTime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

final readonly class FertilizingProposal
{
    public function __construct(private OrchidFertilizingLogs $logs, private OrchidRepottingLogs $repottings) {}

    public function products(): array
    {
        return $this->data('products');
    }

    public function today(UserId $user, int $plantId): array
    {
        $plant = Plant::orchidQuery()->where('user_id', $user->value)->findOrFail($plantId);
        $now = now(JapanTime::TIMEZONE);
        $payload = $this->calculate($user, $plant, $now);

        $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        DB::table('orchid_fertilizing_proposals')->upsert([[
            'plant_id' => $plantId, 'user_id' => $user->value, 'fingerprint' => hash('sha256', $json),
            'payload' => $json, 'calculated_at' => $now,
        ]], ['plant_id', 'user_id', 'fingerprint'], ['fingerprint']);

        return $payload;
    }

    public function calculate(UserId $user, Plant $plant, Carbon $now, ?CareProposalInputs $inputs = null): array
    {
        $plantId = (int) $plant->getKey();
        $today = $now->copy()->startOfDay();
        $category = $plant->getAttribute('category');
        $category = $category === OrchidPlant::UNIDENTIFIED ? 'other_orchid' : $category;
        $guideline = $this->data('guidelines')[$category] ?? null;
        $growth = $guideline['growth_months'] ?? [];
        $resting = in_array($today->month, $guideline['rest_months'] ?? [], true);
        $growing = in_array($today->month, $growth, true);

        if ($inputs !== null) {
            $history = $inputs->logs($plantId, 'fertilizing');
            $previous = $history->first();
            $coated = $history->firstWhere('product_key', 'molcoat');
            $repotting = $inputs->logs($plantId, 'repotting')->first();
        } else {
            $history = $this->logs->forPlant($user, $plantId)->where('worked_at', '<=', $now)
                ->latest('worked_at')->latest('id');
            $previous = (clone $history)->first();
            $coated = (clone $history)->where('product_key', 'molcoat')->first();
            $repotting = $this->repottings->forPlant($user, $plantId)->where('worked_at', '<=', $now)
                ->latest('worked_at')->latest('id')->first();
        }

        $key = $previous?->getAttribute('product_key');
        $product = $this->products()[$key] ?? null;
        $table = $product['table'][$category] ?? $product['table']['general']
            ?? $product['category_examples'][$category] ?? null;
        $productMonths = $table['months'] ?? null;
        $outsideProductMonths = $productMonths !== null && ! in_array($today->month, $productMonths, true);
        $dose = $this->dose($plant, $category, $key, $product, $table, $outsideProductMonths);
        $interval = $product['interval_days'] ?? null;
        $next = $interval === null ? null : $this->day($previous)?->addDays($interval);

        $due = $this->periodEnd($today, $growth);
        if ($productMonths !== null && ($productEnd = $this->periodEnd($today, $productMonths)) !== null) {
            $due = $due === null ? null : min($due, $productEnd);
        }

        $rules = [];
        if ($resting) {
            $rules[] = ['今回は見送り', 'season', 'カテゴリの休止期です。', null];
        }
        if (($repottedOn = $this->day($repotting)) !== null) {
            if ($today->lt($repottedOn->copy()->addDays(14))) {
                $rules[] = ['今回は見送り', 'work_history', '植え替えから14日未満です。根の回復を確認してください。', $due];
            } elseif ($today->lt($repottedOn->copy()->addDays(21))) {
                $rules[] = ['確認', 'work_history', '植え替え後2〜3週間の範囲です。根の回復を確認してください。', $due];
            }
        }
        if (($coatedOn = $this->day($coated)) !== null) {
            if ($today->lt($coatedOn->copy()->addMonthsNoOverflow(6))) {
                $rules[] = ['今回は見送り', 'work_history', 'モルコートの施用から6か月未満です。重ねて追肥しないでください。', $due];
            } elseif ($today->lt($coatedOn->copy()->addMonthsNoOverflow(12))) {
                $rules[] = ['確認', 'work_history', 'モルコートは6〜9か月で溶出、掲載製品は年1回です。容器の被覆期間の表示を確認してください。', $due];
            }
        }
        if (($growing || $resting) && $outsideProductMonths) {
            $rules[] = ['確認', 'product', '今月は選択した製品の使用表の対象外です。', $due];
        }
        if ($dose === null) {
            $rules[] = ['確認', 'product', $key === null
                ? '製品を選んで施肥を記録する、または容器の表示を確認してください。'
                : '用量・倍率は未確認です。容器の表示を確認してください。', $due];
        }
        if (! $growing && ! $resting) {
            $rules[] = ['確認', 'guideline', $growth === []
                ? 'カテゴリの生育期が文書にないため確認が必要です。'
                : '今月は文書に記載された生育期に含まれません。株の生育を確認してください。', $due];
        }
        if ($next !== null && $today->lt($next)) {
            $rules[] = ['今回は見送り', 'work_history', '前回の施肥から製品の頻度（週1回）の間隔に達していません。', $next->toDateString()];
        }
        if ($rules === []) {
            $rules[] = ['次の水やり時に施肥', 'guideline', 'カテゴリの生育期と選択製品の使用条件を満たしています。', $due];
        }

        $reasons = array_map(
            static fn (array $rule): array => ['type' => $rule[1], 'text' => $rule[2]],
            $rules,
        );
        $reasons[] = ['type' => 'guideline', 'text' => '製品ごとの用量は独立した例です。標準量の併用や被覆肥料と液肥の重複施用は避け、弱った株では根の回復を確認してください。'];

        [$status, , , $deadline] = $rules[0];
        $action = match ($status) {
            '今回は見送り' => '施肥を控える',
            '確認' => '株の状態や肥料の表示を確認する',
            '次の水やり時に施肥' => '次の水やり時に選択した肥料を施す',
        };

        $payload = [
            'status' => $status,
            'action' => $action,
            'due_on' => $deadline,
            'reasons' => $reasons,
            'uncertainty' => $guideline === null ? 'カテゴリ別の施肥基準は未確認です。' : null,
            'unconfirmed' => array_keys(array_filter([
                'category_guideline' => $guideline === null,
                'growth_months' => $growth === [],
                'previous_fertilizing' => $previous === null,
                'previous_repotting' => $repotting === null,
                'product' => $product === null,
                'dose' => $dose === null,
                'root_recovery' => true,
                'pot_size' => blank($plant->getAttribute('pot_size')),
                'growing_medium' => blank($plant->getAttribute('growing_medium')),
                'zone' => $plant->getAttribute('zone_id') === null,
            ])),
            'evidence' => [
                'guideline' => ['category' => $category, 'status' => $guideline === null ? '未確認' : '暫定案', 'source' => $guideline],
                'work_history' => [
                    'previous_fertilizing' => $previous?->only(['id', 'worked_at', 'product_key', 'product_name', 'quantity']),
                    'previous_coated' => $coated?->only(['id', 'worked_at']),
                    'previous_repotting' => $repotting?->only(['id', 'worked_at']),
                ],
                'season' => ['date_jst' => $today->toDateString(), 'month_jst' => $today->month],
                'product' => [
                    'key' => $key,
                    'name' => $product['name'] ?? $previous?->getAttribute('product_name'),
                    'form' => $product['form'] ?? null,
                    'source' => $table['source'] ?? $product['source'] ?? null,
                    'dose_source' => $product['dose_source'] ?? null,
                    'dose' => $dose ?? '未確認（容器の表示を確認）',
                ],
                'placement' => $plant->only(['zone_id', 'pot_size', 'growing_medium']),
            ],
        ];

        return $payload;
    }

    private function data(string $file): array
    {
        return json_decode(File::get(resource_path("data/orchid-fertilizing-{$file}.json")), true, flags: JSON_THROW_ON_ERROR);
    }

    private function day(?WorkLog $record): ?Carbon
    {
        return $record === null ? null : Carbon::parse($record->getAttribute('worked_at'), JapanTime::TIMEZONE)->startOfDay();
    }

    /** @param list<int> $months */
    private function periodEnd(Carbon $today, array $months): ?string
    {
        if (! in_array($today->month, $months, true)) {
            return null;
        }
        $month = $today->copy()->startOfMonth();
        for ($offset = 0; $offset < 11 && in_array($month->copy()->addMonth()->month, $months, true); $offset++) {
            $month->addMonth();
        }

        return $month->endOfMonth()->toDateString();
    }

    private function dose(Plant $plant, string $category, ?string $key, ?array $product, ?array $table, bool $outsideMonths): ?array
    {
        if ($outsideMonths || $product === null || in_array($category, ['vanda', 'furan', 'catasetum', 'other_orchid'], true)) {
            return null;
        }

        if ($key === 'molcoat') {
            $pot = mb_convert_kana((string) $plant->getAttribute('pot_size'), 'n');
            $medium = $plant->getAttribute('growing_medium');
            if (! in_array($medium, ['bark_chips', 'sphagnum'], true)
                || preg_match('/^\s*([0-9]+)\s*号\s*$/u', $pot, $matches) !== 1) {
                return null;
            }
            $listed = ['phalaenopsis', 'cattleya', 'oncidium', 'dendrobium_kingianum', 'dendrobium_phalaen',
                'dendrobium_nobile', 'paphiopedilum', 'epidendrum', 'odontoglossum'];
            $group = in_array($category, $listed, true) ? 'listed' : $category;
            $grams = $product['grams'][$group][(int) $matches[1]] ?? null;

            return $grams === null ? null : ['grams' => $medium === 'sphagnum' ? $grams / 2 : $grams];
        }

        $dilution = $table['dilution'] ?? $product['dilution'] ?? null;
        if ($dilution === null) {
            return null;
        }

        $dose = ['dilution' => $dilution];
        if (isset($table['ml_per_2l'])) {
            $dose['ml_per_2l'] = $table['ml_per_2l'];
        }

        return $dose;
    }
}
