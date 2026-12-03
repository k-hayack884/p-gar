<?php

namespace App\Application\UseCases\Orchid;

use App\Domain\ValueObjects\OrchidPlant;
use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Models\Plant;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\Zone;
use App\Support\JapanTime;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

final readonly class MovementProposal
{
    private const OUTDOOR = ['outdoor_shade', 'outdoor_part_sun'];

    public function __construct(private SiteWeather $weather) {}

    public function today(UserId $user, int $plantId): array
    {
        $plant = Plant::orchidQuery()->where('user_id', $user->value)->findOrFail($plantId);
        $now = now(JapanTime::TIMEZONE);
        $payload = $this->calculate($user, $plant, $now);

        $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $key = ['plant_id' => $plantId, 'user_id' => $user->value, 'fingerprint' => hash('sha256', $json)];
        $proposals = DB::table('orchid_movement_proposals');
        $proposals->upsert([$key + ['payload' => $json, 'calculated_at' => $now]], array_keys($key), ['fingerprint']);

        return $payload + ['calculated_at' => $proposals->where($key)->value('calculated_at')];
    }

    public function calculate(UserId $user, Plant $plant, CarbonInterface $now, ?CareProposalInputs $inputs = null): array
    {
        $zones = Zone::query()->where('user_id', $user->value);
        $zone = $inputs !== null ? $inputs->zone($plant->getAttribute('zone_id')) : (clone $zones)->find($plant->getAttribute('zone_id'));
        $exposure = $zone?->getAttribute('exposure');
        $outdoor = in_array($exposure, self::OUTDOOR, true);
        $indoor = $exposure === 'indoor';

        $category = $plant->getAttribute('category');
        $category = $category === OrchidPlant::UNIDENTIFIED ? 'other_orchid' : $category;
        $guidelines = json_decode(File::get(resource_path('data/orchid-movement-guidelines.json')), true, flags: JSON_THROW_ON_ERROR);
        $guideline = $guidelines[$category] ?? null;
        $minimum = $guideline['minimum_c'] ?? null;
        $outdoorMinimum = $guideline['outdoor_minimum_c'] ?? null;
        $forecast = $this->forecast($user, $outdoor || ($indoor && $outdoorMinimum !== null) ? $zone : null, $now, $inputs);
        $daily = $forecast['daily_minimum_c'] ?? [];
        $fetchFailed = ($forecast['last_fetch_succeeded'] ?? null) === false;
        $coldDay = null;
        foreach ($daily as $day => $temperature) {
            if ($minimum !== null && $temperature < $minimum) {
                $coldDay = $day;
                break;
            }
        }

        $rules = [];
        $unconfirmed = [];
        if (! $indoor && ! $outdoor) {
            $unconfirmed[] = '置き場の環境を確認してください。';
            $rules[] = ['確認', 'zone', '株の置き場または置き場の環境が未設定です。', null];
        }
        if ($minimum === null) {
            $unconfirmed[] = 'カテゴリの最低温度の目安を確認してください。';
            $rules[] = ['確認', 'guideline', 'カテゴリに適用できる最低温度の目安は未確認です。', null];
        }
        if ($outdoor && $coldDay !== null) {
            $reason = "屋外の最低気温予報が{$coldDay}に目安の{$minimum}℃を下回ります。";
            if ($fetchFailed) {
                $reason .= '最新の取得に失敗している保存済みの予報による判定です。';
            }
            $rules[] = ['室内へ移動', 'forecast', $reason, $coldDay];
        }
        if (($outdoor || ($indoor && $outdoorMinimum !== null)) && $daily === []) {
            $unconfirmed[] = '屋外の最低気温予報を確認してください。';
            $rules[] = ['確認', 'forecast', '利用できる屋外の最低気温予報がありません。', null];
        }
        if ($indoor && $outdoorMinimum === null) {
            $unconfirmed[] = '屋外管理を開始できる数値条件を確認してください。';
        }
        $canMoveOut = $indoor && $outdoorMinimum !== null && $daily !== [] && min($daily) >= $outdoorMinimum;
        if ($fetchFailed && ($canMoveOut || ($outdoor && $rules === []))) {
            $message = '屋外の最低気温予報の最新の取得に失敗しています。予報を確認してください。';
            $unconfirmed[] = $message;
            $rules[] = ['確認', 'forecast', $message, null];
        }
        $canMoveOut = $canMoveOut && ! $fetchFailed;
        if ($canMoveOut) {
            $rules[] = ['屋外へ移動してよい', 'forecast', "取得範囲の最低外気温予報が屋外管理の条件である{$outdoorMinimum}℃以上です。", null];
        }
        if ($indoor && ! $canMoveOut && $minimum !== null) {
            $unconfirmed[] = '室温の実測値を入力してください';
            $rules[] = ['確認', 'zone', '室内の置き場が最低温度の目安を満たすか、室温の実測値で確認してください。', null];
        }
        if ($rules === []) {
            $rules[] = ['今回は移動なし', 'forecast', '取得範囲では最低気温予報が最低温度の目安を下回りません。', null];
        }

        [$action, , , $dueOn] = $rules[0];
        $reasons = array_map(static fn (array $rule): array => ['type' => $rule[1], 'text' => $rule[2]], $rules);
        if ($dueOn === null) {
            $reasons[] = ['type' => 'guideline', 'text' => '移動期限を算出できる条件がありません。'];
        }

        $destinationExposures = match ($action) {
            '室内へ移動' => ['indoor'],
            '屋外へ移動してよい' => self::OUTDOOR,
            default => [],
        };
        $destinations = [];
        if ($destinationExposures !== []) {
            $destinations = $inputs !== null ? $inputs->destinations((int) $zone->getAttribute('site_id'), $destinationExposures) : $zones->where('site_id', $zone->getAttribute('site_id'))
                ->where('cultivation_type', Zone::ORCHID_CULTIVATION_TYPE)
                ->whereIn('exposure', $destinationExposures)->orderBy('id')
                ->get(['id', 'site_id', 'name', 'exposure'])->toArray();
            if ($destinations === []) {
                $reasons[] = ['type' => 'zone', 'text' => '条件に合う登録済みの置き場がありません。'];
            }
        }

        $payload = [
            'status' => $action,
            'action' => $action,
            'due_on' => $dueOn,
            'reasons' => $reasons,
            'unconfirmed' => $unconfirmed,
            'uncertainty' => $minimum === null ? 'カテゴリに適用できる最低温度は未確認です。' : null,
            'destination_candidates' => $destinations,
            'evidence' => [
                'guideline' => $guideline,
                'forecast' => $forecast,
                'zone' => $zone?->only(['id', 'site_id', 'exposure']),
            ],
        ];

        return $payload;
    }

    private function forecast(UserId $user, ?Zone $zone, CarbonInterface $now, ?CareProposalInputs $inputs): ?array
    {
        $site = $zone === null ? null : ($inputs !== null ? $inputs->site($zone->getAttribute('site_id')) : Site::query()->where('user_id', $user->value)->find($zone->getAttribute('site_id')));
        if ($site === null) {
            return null;
        }

        $forecast = $inputs !== null ? $inputs->forecast((int) $site->getKey()) : $this->weather->latest($user, (int) $site->getKey());
        $start = $now->copy()->startOfHour()->format('Y-m-d\TH:i');
        $daily = [];
        if ($forecast['last_success_at'] !== null) {
            foreach ($forecast['hourly'] as $hour) {
                if ($hour['time'] >= $start) {
                    $day = substr($hour['time'], 0, 10);
                    $temperature = $hour['temperature_2m'];
                    $daily[$day] = min($daily[$day] ?? $temperature, $temperature);
                }
            }
        }
        ksort($daily);

        return [
            'site_id' => $site->getKey(),
            'last_success_at' => $forecast['last_success_at'],
            'last_fetch_succeeded' => $forecast['last_fetch_succeeded'],
            'daily_minimum_c' => $daily,
        ];
    }
}
