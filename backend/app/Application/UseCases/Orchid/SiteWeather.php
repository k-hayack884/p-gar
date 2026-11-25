<?php

namespace App\Application\UseCases\Orchid;

use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Repositories\Concerns\ScopesByOwnUser;
use App\Infrastructure\Weather\OpenMeteoClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

final class SiteWeather
{
    /** @use ScopesByOwnUser<Site> */
    use ScopesByOwnUser;

    public function __construct(private readonly OpenMeteoClient $client) {}

    /**
     * @param  array{latitude?: numeric-string|int|float|null, longitude?: numeric-string|int|float|null}  $coordinates
     * @return array{latitude: float|null, longitude: float|null}
     */
    public function updateCoordinates(UserId $user, int $siteId, array $coordinates): array
    {
        $site = $this->scopeByOwnUser(Site::query(), $user)->findOrFail($siteId);
        $site->update($coordinates);
        $site->refresh();

        $latitude = $site->getAttribute('latitude');
        $longitude = $site->getAttribute('longitude');

        return [
            'latitude' => $latitude === null ? null : (float) $latitude,
            'longitude' => $longitude === null ? null : (float) $longitude,
        ];
    }

    /** @return array<string, mixed> */
    public function latest(UserId $user, int $siteId): array
    {
        $site = $this->scopeByOwnUser(Site::query(), $user)->findOrFail($siteId);
        $forecast = DB::table('site_weather_forecasts')->where('site_id', $site->getKey())->first();
        $success = $forecast->last_success_at ?? null;
        $failure = $forecast->last_failure_at ?? null;

        return [
            'timezone' => OpenMeteoClient::TIMEZONE,
            'hourly' => isset($forecast->hourly) ? json_decode($forecast->hourly, true, flags: JSON_THROW_ON_ERROR) : [],
            'last_success_at' => $success,
            'last_failure_at' => $failure,
            'last_fetch_succeeded' => $success === null && $failure === null ? null : $success > $failure,
        ];
    }

    public function refreshAll(): int
    {
        $failures = 0;
        foreach (Site::query()->whereNotNull('latitude')->whereNotNull('longitude')->lazyById() as $site) {
            if (! $this->refresh($site)) {
                $failures++;
            }
        }

        return $failures;
    }

    private function refresh(Site $site): bool
    {
        $latitude = $site->getAttribute('latitude');
        $longitude = $site->getAttribute('longitude');
        $attempt = now(OpenMeteoClient::TIMEZONE)->format('Y-m-d H:i:s.u');
        try {
            $hourly = $this->client->forecast((string) $latitude, (string) $longitude);
        } catch (ConnectionException|RequestException|UnexpectedValueException) {
            $hourly = null;
        }

        DB::transaction(function () use ($site, $latitude, $longitude, $attempt, $hourly): void {
            $current = Site::query()->lockForUpdate()->find($site->getKey());
            if ($current === null || $current->getAttribute('latitude') !== $latitude || $current->getAttribute('longitude') !== $longitude) {
                return;
            }

            $forecast = DB::table('site_weather_forecasts')->where('site_id', $site->getKey())->first();
            $timestamp = $hourly === null ? 'last_failure_at' : 'last_success_at';
            if (($forecast->{$timestamp} ?? '') > $attempt) {
                return;
            }

            $values = [$timestamp => $attempt];
            if ($hourly !== null) {
                $values['hourly'] = json_encode($hourly, JSON_THROW_ON_ERROR);
            }

            DB::table('site_weather_forecasts')->updateOrInsert(['site_id' => $site->getKey()], $values);
        });

        return $hourly !== null;
    }
}
