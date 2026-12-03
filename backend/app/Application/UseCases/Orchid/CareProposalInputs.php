<?php

namespace App\Application\UseCases\Orchid;

use App\Domain\ValueObjects\ImageableType;
use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Models\Observation;
use App\Infrastructure\Models\OrchidPhotoAnalysis;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\WorkLog;
use App\Infrastructure\Models\Zone;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class CareProposalInputs
{
    private Collection $zones;

    private Collection $zonesBySite;

    private Collection $sites;

    private Collection $forecasts;

    private Collection $observations;

    private Collection $logs;

    private Collection $epochs;

    private Collection $photos;

    private Collection $movementTimes;

    public function __construct(UserId $user, array $plantIds, CarbonInterface $now)
    {
        $this->zones = Zone::query()->where('user_id', $user->value)->orderBy('id')->get()->keyBy('id');
        $this->zonesBySite = $this->zones->groupBy('site_id');
        $this->sites = Site::query()->where('user_id', $user->value)
            ->whereIn('id', $this->zones->pluck('site_id')->unique())->get()->keyBy('id');
        $this->forecasts = DB::table('site_weather_forecasts')->whereIn('site_id', $this->sites->keys())
            ->get()->keyBy('site_id')->map(SiteWeather::decodeForecast(...));
        $this->observations = Observation::query()->whereIn('plant_id', $plantIds)->where('observed_at', '<=', $now)
            ->latest('observed_at')->latest('id')->get()->groupBy('plant_id');
        $this->logs = WorkLog::query()->where('user_id', $user->value)
            ->where('loggable_type', ImageableType::Plant->value)->whereIn('loggable_id', $plantIds)
            ->whereIn('work_type', ['watering', 'fertilizing', 'repotting'])->where('worked_at', '<=', $now)
            ->latest('worked_at')->latest('id')->get()->groupBy(['loggable_id', 'work_type']);
        $this->epochs = DB::table('orchid_condition_epochs')->whereIn('plant_id', $plantIds)
            ->where('started_at', '<=', $now)->orderByDesc('started_at')->get()->groupBy('plant_id');
        $this->photos = OrchidPhotoAnalysis::query()
            ->select('orchid_photo_analyses.*', 'photos.imageable_id as plant_id')
            ->join('photos', 'photos.id', '=', 'orchid_photo_analyses.photo_id')
            ->where('photos.user_id', $user->value)->where('photos.imageable_type', ImageableType::Plant->value)
            ->whereIn('photos.imageable_id', $plantIds)->where('photos.taken_at', '<=', $now)
            ->whereNull('orchid_photo_analyses.failure_reason')
            ->orderByDesc('photos.taken_at')->orderByDesc('orchid_photo_analyses.id')
            ->get()->groupBy('plant_id');
        $this->movementTimes = DB::table('orchid_movement_proposals')->where('user_id', $user->value)
            ->whereIn('plant_id', $plantIds)->get(['plant_id', 'fingerprint', 'calculated_at'])
            ->groupBy('plant_id')->map(static fn (Collection $rows): Collection => $rows->pluck('calculated_at', 'fingerprint'));
    }

    public function zone(?int $id): ?Zone
    {
        return $this->zones->get($id);
    }

    public function site(?int $id): ?Site
    {
        return $this->sites->get($id);
    }

    public function forecast(int $siteId): array
    {
        return $this->forecasts->get($siteId, SiteWeather::decodeForecast(null));
    }

    public function destinations(int $siteId, array $exposures): array
    {
        return $this->zonesBySite->get($siteId, collect())
            ->where('cultivation_type', Zone::ORCHID_CULTIVATION_TYPE)->whereInStrict('exposure', $exposures)
            ->map(static fn (Zone $zone): array => $zone->only(['id', 'site_id', 'name', 'exposure']))
            ->values()->all();
    }

    public function observations(int $plantId): Collection
    {
        return $this->observations->get($plantId, collect());
    }

    public function logs(int $plantId, string $type): Collection
    {
        return $this->logs->get($plantId)?->get($type) ?? collect();
    }

    public function epochs(int $plantId): Collection
    {
        return $this->epochs->get($plantId, collect());
    }

    public function photo(int $plantId): ?OrchidPhotoAnalysis
    {
        return $this->photos->get($plantId)?->first();
    }

    public function movementTime(int $plantId, string $fingerprint): ?string
    {
        return $this->movementTimes->get($plantId)?->get($fingerprint);
    }
}
