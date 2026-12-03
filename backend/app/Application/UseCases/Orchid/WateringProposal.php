<?php

namespace App\Application\UseCases\Orchid;

use App\Domain\ValueObjects\ImageableType;
use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Models\Observation;
use App\Infrastructure\Models\OrchidPhotoAnalysis;
use App\Infrastructure\Models\Plant;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\WorkLog;
use App\Infrastructure\Models\Zone;
use App\Support\JapanTime;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

final readonly class WateringProposal
{
    public function __construct(private SiteWeather $weather, private WateringIntervalAdjustment $intervalAdjustment) {}

    public function today(UserId $user, int $plantId): array
    {
        $plant = Plant::orchidQuery()->where('user_id', $user->value)->findOrFail($plantId);
        $now = now(JapanTime::TIMEZONE);
        $payload = $this->calculate($user, $plant, $now);

        $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        DB::table('orchid_watering_proposals')->upsert([[
            'plant_id' => $plantId, 'user_id' => $user->value, 'fingerprint' => hash('sha256', $json),
            'payload' => $json, 'calculated_at' => $now,
        ]], ['plant_id', 'user_id', 'fingerprint'], ['fingerprint']);

        return $payload;
    }

    public function calculate(UserId $user, Plant $plant, CarbonInterface $now, ?CareProposalInputs $inputs = null): array
    {
        $plantId = (int) $plant->getKey();
        $date = $now->toDateString();
        $zone = $inputs !== null ? $inputs->zone($plant->getAttribute('zone_id')) : Zone::query()->where('user_id', $user->value)->find($plant->getAttribute('zone_id'));
        $guidelines = json_decode(File::get(resource_path('data/orchid-watering-guidelines.json')), true, flags: JSON_THROW_ON_ERROR);
        $category = $plant->getAttribute('category');
        $guideline = $guidelines[$category] ?? null;
        $weather = $this->weatherEvidence($user, $zone, $now, $inputs);
        $observation = $inputs !== null ? $inputs->observations($plantId)->first() : Observation::query()->where('plant_id', $plantId)->where('observed_at', '<=', $now)
            ->latest('observed_at')->latest('id')->first();
        $lastWatering = $inputs !== null ? $inputs->logs($plantId, 'watering')->first()?->getAttribute('worked_at') : WorkLog::query()->where('user_id', $user->value)
            ->where('loggable_type', ImageableType::Plant->value)->where('loggable_id', $plantId)
            ->where('work_type', 'watering')->where('worked_at', '<=', $now)->max('worked_at');
        $photo = $this->photoEvidence($user, $plantId, $now, $inputs);

        $todayObservation = $observation !== null && str_starts_with((string) $observation->getAttribute('observed_at'), $date);
        $dryness = $todayObservation ? WateringIntervalAdjustment::normalizeTerm($observation->getAttribute('pot_dryness')) : '';
        $growth = $todayObservation ? WateringIntervalAdjustment::normalizeTerm($observation->getAttribute('new_growth')) : '';
        if ($todayObservation && $growth === '' && $dryness === RecordMoistureCheck::WET
            && $observation->getAttribute('client_uuid') !== null) {
            $earlier = $inputs !== null ? $inputs->observations($plantId)->filter(
                static fn (Observation $entry): bool => $entry->getAttribute('client_uuid') === null
                    && $entry->getAttribute('observed_at') >= $date.' 00:00:00'
                    && $entry->getAttribute('observed_at') <= $observation->getAttribute('observed_at')
            ) : Observation::query()->toBase()->where('plant_id', $plantId)->whereNull('client_uuid')
                ->whereBetween('observed_at', [$date.' 00:00:00', $observation->getAttribute('observed_at')])
                ->whereNotNull('new_growth')->latest('observed_at')->latest('id')->select('new_growth')->cursor();
            foreach ($earlier as $entry) {
                $growth = WateringIntervalAdjustment::normalizeTerm($entry->new_growth);
                if ($growth !== '') {
                    break;
                }
            }
        }
        $growing = in_array($growth, ['生育中', '生育期', '新根が伸びている'], true);
        $resting = in_array($growth, ['休眠中', '休眠期', '落葉して休眠中'], true);
        $wet = in_array($dryness, ['湿っている', 'まだ湿っていた', 'まだ湿っている', '鉢の中心が湿っている'], true);
        $dry = in_array($dryness, WateringIntervalAdjustment::DRY_TERMS, true);
        $recentWateringAfterObservation = $todayObservation && $lastWatering !== null
            && $lastWatering >= $observation->getAttribute('observed_at');

        $unconfirmed = array_keys(array_filter([
            'category_guideline' => $guideline === null,
            'pot_center_dryness' => (! $wet && ! $dry) || $recentWateringAfterObservation,
            'growth_stage' => ! $resting && ! $growing,
            'photo_findings' => $photo === null,
            'previous_watering' => $lastWatering === null,
            'pot_type' => $plant->getAttribute('pot_type') === null,
            'growing_medium' => $plant->getAttribute('growing_medium') === null,
            'placement' => $zone?->getAttribute('exposure') === null,
            'actual_rain_exposure' => $zone?->getAttribute('exposure') !== 'indoor',
            'forecast' => $weather['status'] !== 'available',
        ]));

        $deferral = match (true) {
            $recentWateringAfterObservation => ['observation', '乾きの観察後に水やりの記録があります。鉢内を再確認してください。'],
            $wet => ['observation', '今日の観察で鉢内に湿り気があります。'],
            $category === 'catasetum' && $resting => ['guideline', 'カタセタムは落葉して休眠したら断水が基本です。花茎や新根の状態を確認してください。'],
            default => null,
        };

        $rainExpected = in_array($zone?->getAttribute('rain_exposure'), ['exposed', null], true)
            && in_array($zone?->getAttribute('exposure'), ['outdoor_shade', 'outdoor_part_sun', null], true)
            && array_filter($weather['hourly'], static fn (array $hour): bool => $hour['precipitation'] > 0) !== [];
        [$action, $reasonType, $reason] = match (true) {
            $recentWateringAfterObservation => ['鉢の中心の水苔を確認', ...$deferral],
            $deferral !== null => ['見送り', ...$deferral],
            ! $dry => ['鉢の中心の水苔を確認', 'observation', '今日の鉢内の乾きが確認できていません。水苔以外の植え込み材も中心の乾きを確かめてください。'],
            $rainExpected => ['鉢の中心の水苔を確認', 'forecast', '置き場に降水予報があります。雨が当たるか、実際に鉢が濡れたか確認してください。'],
            $resting => ['鉢の中心の水苔を確認', 'guideline', '休眠の観察があるため、株の状態と水管理の基準を確認してください。'],
            ($category === 'catasetum' && ! $growing) || in_array($category, ['epidendrum', 'vanda'], true) => ['鉢の中心の水苔を確認', 'guideline', '基準の対象となる生育段階、系統や栽培条件を確認してください。'],
            default => ['今日水やり', 'observation', '今日の観察で鉢内の乾きが確認できています。'],
        };

        $payload = [
            'action' => $action,
            'due_on' => $date,
            'reasons' => [['type' => $reasonType, 'text' => $reason]],
            'uncertainty' => $guideline === null ? 'カテゴリ別の基準は未確認です。洋ラン一般の目安として鉢内の乾きに沿って判断しています。' : null,
            'unconfirmed' => $unconfirmed,
            'evidence' => [
                'guideline' => ['category' => $category, 'status' => $guideline === null ? '未確認' : '暫定案', 'source' => $guideline, 'month_jst' => $now->month],
                'forecast' => $weather,
                'observation' => [
                    'record' => $observation?->only(['id', 'observed_at', 'pot_dryness', 'new_growth', 'flowering', 'medium_degradation']),
                    'previous_watering_at' => $lastWatering,
                    'pot_type' => $plant->getAttribute('pot_type'),
                    'pot_size' => $plant->getAttribute('pot_size'),
                    'growing_medium' => $plant->getAttribute('growing_medium'),
                    'mixed_media' => $plant->getAttribute('mixed_media'),
                    'placement' => $zone?->getAttribute('exposure'),
                    'rain_exposure' => $zone?->getAttribute('rain_exposure'),
                ],
                'photo_findings' => $photo,
            ],
        ];

        $adjustment = $this->intervalAdjustment->calculate($user->value, $plantId, $category, $lastWatering, $now, $inputs);
        if ($adjustment !== null) {
            $payload['next_check_on'] = $adjustment['next_check_on'];
            $payload['evidence']['interval_adjustment'] = $adjustment['evidence'];
        }

        return $payload;
    }

    private function weatherEvidence(UserId $user, ?Zone $zone, CarbonInterface $now, ?CareProposalInputs $inputs): array
    {
        $site = $zone === null ? null : ($inputs !== null ? $inputs->site($zone->getAttribute('site_id')) : Site::query()->where('user_id', $user->value)->find($zone->getAttribute('site_id')));
        $forecast = $site === null ? [] : ($inputs !== null ? $inputs->forecast((int) $site->getKey()) : $this->weather->latest($user, (int) $site->getKey()));
        $start = $now->copy()->startOfHour()->format('Y-m-d\TH:i');
        $date = $now->toDateString();
        $hourly = [];
        foreach ($forecast['hourly'] ?? [] as $hour) {
            if ($hour['time'] >= $start && str_starts_with($hour['time'], $date)) {
                $hourly[] = array_intersect_key($hour, array_flip(['time', 'precipitation', 'relative_humidity_2m']));
            }
        }

        $lastSuccess = $forecast['last_success_at'] ?? null;

        return [
            'status' => $lastSuccess === null ? 'missing' : ($hourly === [] ? 'expired' : 'available'),
            'last_success_at' => $lastSuccess,
            'last_fetch_succeeded' => $forecast['last_fetch_succeeded'] ?? null,
            'hourly' => $hourly,
        ];
    }

    private function photoEvidence(UserId $user, int $plantId, CarbonInterface $now, ?CareProposalInputs $inputs): ?array
    {
        $analysis = $inputs !== null ? $inputs->photo($plantId) : OrchidPhotoAnalysis::query()
            ->select('orchid_photo_analyses.*')
            ->join('photos', 'photos.id', '=', 'orchid_photo_analyses.photo_id')
            ->where('photos.user_id', $user->value)->where('photos.imageable_type', ImageableType::Plant->value)
            ->where('photos.imageable_id', $plantId)->where('photos.taken_at', '<=', $now)
            ->whereNull('orchid_photo_analyses.failure_reason')
            ->orderByDesc('photos.taken_at')->orderByDesc('orchid_photo_analyses.id')->first();

        return $analysis === null ? null : [
            'analysis_id' => $analysis->getKey(),
            'photo_id' => $analysis->getAttribute('photo_id'),
            'analyzed_at' => $analysis->getAttribute('created_at')->toJSON(),
            'effective_findings' => $analysis->effectiveFindings(),
        ];
    }
}
