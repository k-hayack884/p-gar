<?php

namespace App\Application\UseCases\Orchid;

use App\Application\Services\Orchid\AlertDecisionClient;
use App\Domain\Orchid\TemperatureAlertRules;
use App\Domain\ValueObjects\OrchidPlant;
use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Models\Plant;
use App\Infrastructure\Models\Zone;
use App\Support\JapanTime;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Throwable;

final class AlertEvaluator
{
    public function __construct(
        private readonly TemperatureAlertRules $rules,
        private readonly AlertDecisionClient $decisionClient,
    ) {}

    /** @return array{windows: list<array>, held: list<array>} */
    public function windowsFor(UserId $user, CarbonImmutable $now): array
    {
        /** @var Builder<Plant> $placementQuery */
        $placementQuery = Plant::orchidQuery()
            ->join('zones', 'zones.id', '=', 'plants.zone_id')
            ->join('sites', 'sites.id', '=', 'zones.site_id')
            ->where('sites.user_id', $user->value)
            ->whereColumn('zones.user_id', 'sites.user_id')
            ->whereColumn('plants.user_id', 'sites.user_id')
            ->where('zones.cultivation_type', Zone::ORCHID_CULTIVATION_TYPE)
            ->distinct()
            ->orderBy('zones.id')->orderBy('plants.category');
        $placements = $placementQuery->toBase()->get(['zones.site_id', 'zones.id as placement_id', 'zones.exposure', 'plants.category']);
        $forecasts = DB::table('site_weather_forecasts')
            ->whereIn('site_id', $placements->pluck('site_id')->unique())
            ->get()->keyBy('site_id');
        $evaluations = [];
        foreach ($placements->groupBy('site_id') as $siteId => $sitePlacements) {
            $forecast = SiteWeather::decodeForecast($forecasts->get($siteId));
            $zone = new DateTimeZone(JapanTime::TIMEZONE);
            $lastSuccess = $forecast['last_success_at'] === null
                ? null
                : new DateTimeImmutable($forecast['last_success_at'], $zone);
            $hours = [];
            if ($lastSuccess !== null) {
                foreach ($forecast['hourly'] as $hour) {
                    $time = new DateTimeImmutable($hour['time'], $zone);
                    $hours[] = [
                        'time' => $time,
                        'valid_at' => $time,
                        'fetched_at' => $lastSuccess,
                        'temperature_c' => isset($hour['temperature_2m']) ? (float) $hour['temperature_2m'] : null,
                        'evidence_ref' => "site_weather_forecasts:{$siteId}:".$time->format(DATE_ATOM),
                    ];
                }
            }

            foreach ($sitePlacements as $placement) {
                $evaluations[] = $this->rules->evaluatePlacement(
                    $siteId,
                    $placement->placement_id,
                    $placement->category === OrchidPlant::UNIDENTIFIED ? 'other_orchid' : $placement->category,
                    $placement->exposure ?? '',
                    $hours,
                    $lastSuccess,
                    $now,
                );
            }
        }

        $result = $this->rules->toAlertWindows($evaluations);
        $windows = [];
        foreach ($result['windows'] as $window) {
            try {
                $decision = $this->decisionClient->decide($window);
            } catch (Throwable) {
                $decision = ['decision' => 'hold'];
            }

            if ($decision['decision'] === 'decline') {
                continue;
            }
            if ($decision['decision'] === 'notify') {
                $window['decision_source'] = 'rule+ai';
                $window['model_version'] = $decision['model_version'];
                $window['prompt_version'] = $decision['prompt_version'];
            } else {
                $window['reason_codes'][] = 'ai_unavailable';
            }
            $windows[] = $window;
        }

        $held = [];
        foreach ($result['held'] as $hold) {
            $id = $hold['placement_id'];
            $held[$id] ??= ['site_id' => $hold['site_id'], 'placement_id' => $id, 'reason_codes' => []];
            $held[$id]['reason_codes'] = array_values(array_unique([...$held[$id]['reason_codes'], ...$hold['reason_codes']]));
        }

        return ['windows' => $windows, 'held' => array_values($held)];
    }
}
