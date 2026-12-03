<?php

namespace App\Application\UseCases\Orchid;

use App\Domain\ValueObjects\OrchidPlant;
use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Models\Observation;
use App\Infrastructure\Models\Plant;
use App\Infrastructure\Repositories\OrchidRepottingLogs;
use App\Support\JapanTime;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

final readonly class RepottingProposal
{
    public function __construct(private OrchidRepottingLogs $logs) {}

    public function today(UserId $user, int $plantId): array
    {
        $plant = Plant::orchidQuery()->where('user_id', $user->value)->findOrFail($plantId);
        $now = now(JapanTime::TIMEZONE);
        $payload = $this->calculate($user, $plant, $now);

        $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        DB::table('orchid_repotting_proposals')->upsert([[
            'plant_id' => $plantId, 'user_id' => $user->value, 'fingerprint' => hash('sha256', $json),
            'payload' => $json, 'calculated_at' => $now,
        ]], ['plant_id', 'user_id', 'fingerprint'], ['fingerprint']);

        return $payload;
    }

    public function calculate(UserId $user, Plant $plant, CarbonInterface $now, ?CareProposalInputs $inputs = null): array
    {
        $plantId = (int) $plant->getKey();
        $category = $plant->getAttribute('category');
        $category = $category === OrchidPlant::UNIDENTIFIED ? 'other_orchid' : $category;
        $guidelines = json_decode(File::get(resource_path('data/orchid-repotting-guidelines.json')), true, flags: JSON_THROW_ON_ERROR);
        $guideline = $guidelines[$category] ?? null;

        $previous = $inputs !== null ? $inputs->logs($plantId, 'repotting')->first()
            : $this->logs->forPlant($user, $plantId)->where('worked_at', '<=', $now)
                ->latest('worked_at')->latest('id')->first();
        $observations = $inputs !== null ? $inputs->observations($plantId)
            : Observation::query()->where('plant_id', $plantId)->where('observed_at', '<=', $now)
                ->latest('observed_at')->latest('id')->cursor();
        $fields = ['flowering', 'medium_degradation', 'new_growth'];
        $terms = [];
        $fieldEvidence = [];
        $latestObservation = null;
        foreach ($observations as $observation) {
            $latestObservation ??= $observation;
            $observedAt = $observation->getAttribute('observed_at');
            if ($previous !== null && $observedAt <= $previous->getAttribute('worked_at')) {
                break;
            }
            foreach (array_diff($fields, array_keys($terms)) as $field) {
                $term = $this->term($observation, $field);
                if ($term !== '') {
                    $terms[$field] = $term;
                    $fieldEvidence[$field] = ['id' => $observation->getKey(), 'observed_at' => $observedAt, 'value' => $term];
                }
            }
            if (count($terms) === count($fields)) {
                break;
            }
        }

        $flowering = match ($terms['flowering'] ?? null) {
            '開花中' => true,
            '花後', '開花していない' => false,
            default => null,
        };
        $degraded = match ($terms['medium_degradation'] ?? null) {
            '劣化している', '劣化あり', '傷んでいる' => true,
            '劣化なし', '劣化していない' => false,
            default => null,
        };
        $rootsMoving = match ($terms['new_growth'] ?? null) {
            '新根が伸びている', '新根が出始めた' => true,
            '新根の動きなし' => false,
            default => null,
        };

        $growthTiming = in_array($category, ['cattleya', 'zygopetalum'], true) && $rootsMoving === true;
        $cattleyaTiming = $category === 'cattleya' && $growthTiming;
        $degradedFuranSphagnum = $category === 'furan' && $plant->getAttribute('growing_medium') === 'sphagnum';
        $nobileAfterFlowering = $category === 'dendrobium_nobile' && ($terms['flowering'] ?? null) === '花後';
        $cycle = $guideline['cycle'] ?? '';
        // A range has elapsed after its upper bound.
        $cycleExceeded = $previous !== null
            && preg_match('/(?:[0-9]+〜)?([0-9]+)年/u', $cycle, $cycleYears) === 1
            && $now->greaterThan(Carbon::parse($previous->getAttribute('worked_at'), JapanTime::TIMEZONE)
                ->addYearsNoOverflow((int) $cycleYears[1]));
        [$status, $action, $type, $reason] = match (true) {
            $flowering === true => ['経過観察', '開花が終わるまで根と植え込み材を観察', 'observation', '開花中の植え替えは原則避けます。'],
            $flowering === false && $degraded === true && ($cattleyaTiming || $degradedFuranSphagnum) => ['適期', '根を確認して植え替える', 'guideline', '植え込み材の劣化があり、観察した状態がカテゴリ別の基準に合います。'],
            $degraded === true && $nobileAfterFlowering => ['準備', '花後の株と植え込み材を確認', 'guideline', 'ノビル系は花後の5〜6月を目安に、材料の劣化や鉢詰まりを確認します。'],
            $degraded === true => ['準備', '根の傷みや鉢詰まり、植え替えの条件を確認', 'observation', '植え込み材の劣化が確認されています。'],
            $growthTiming => ['準備', '植え込み材の劣化と鉢詰まりを確認', 'guideline', 'カテゴリ別の基準が目安にする新根の動きが確認されています。'],
            $cycleExceeded => ['準備', '植え込み材の劣化と鉢詰まりを確認', 'guideline', '植え替えの周期の目安を過ぎています。'],
            default => ['経過観察', '開花・新根・植え込み材と鉢の状態を確認', 'observation', '適期と判断できる条件が確認できていません。'],
        };

        $reasons = [
            ['type' => $type, 'text' => $reason],
            ['type' => 'guideline', 'text' => '定期交換の周期は目安です。劣化・根の傷み・鉢詰まりを優先し、深刻な根腐れは適期を待たず個別に対応してください。'],
        ];
        foreach (['flowering' => '開花', 'medium_degradation' => '植え込み材の劣化', 'new_growth' => '新根'] as $field => $label) {
            if (isset($fieldEvidence[$field])) {
                $evidence = $fieldEvidence[$field];
                $reasons[] = ['type' => 'observation', 'text' => "{$label}の観察（{$evidence['observed_at']}）は「{$evidence['value']}」です。"];
            }
        }
        if ($cycleExceeded && $flowering !== true) {
            $reasons[] = [
                'type' => 'guideline',
                'text' => "周期の目安（{$cycle}）を過ぎたので、鉢内の材料の劣化と鉢詰まりを確認してください。",
                'sources' => $guideline['sources'],
            ];
        }

        $payload = [
            'status' => $status,
            'action' => $action,
            'due_on' => $now->toDateString(),
            'reasons' => $reasons,
            'uncertainty' => $guideline === null ? 'カテゴリ別の基準は無い（出典なし）。' : null,
            'unconfirmed' => array_keys(array_filter([
                'category_guideline' => $guideline === null,
                'previous_repotting' => $previous === null,
                'new_root_growth' => $rootsMoving === null,
                'root_crowding' => true,
                'root_damage' => true,
                'medium_degradation' => $degraded === null,
                'flowering' => $flowering === null,
                'growing_medium' => $category === 'furan' && blank($plant->getAttribute('growing_medium')),
            ])),
            'evidence' => [
                'guideline' => ['category' => $category, 'status' => $guideline === null ? '未確認' : '暫定案', 'source' => $guideline],
                'observation' => [
                    'record' => $latestObservation?->only(['id', 'observed_at', ...$fields]),
                    'used' => $fieldEvidence !== [],
                    'fields' => $fieldEvidence,
                ],
                'work_history' => ['previous_repotting_id' => $previous?->getKey(), 'previous_repotting_at' => $previous?->getAttribute('worked_at')],
                'season' => ['date_jst' => $now->toDateString(), 'month_jst' => $now->month],
            ],
        ];

        return $payload;
    }

    private function term(Observation $observation, string $field): string
    {
        return preg_replace('/\A[\s\x00\x{3000}]+|[\s\x00\x{3000}]+\z/u', '', $observation->getAttribute($field) ?? '') ?? '';
    }
}
