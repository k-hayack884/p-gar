<?php

namespace App\Application\UseCases\Orchid;

use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\Zone;
use App\Infrastructure\Repositories\Concerns\ScopesByOwnUser;
use App\Infrastructure\Weather\OpenMeteoClient;
use App\Support\JapanTime;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\DB;
use Throwable;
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
        return DB::transaction(function () use ($user, $siteId, $coordinates): array {
            $query = $this->scopeByOwnUser(Site::query(), $user);
            $query->lockForUpdate();
            $site = $query->findOrFail($siteId);
            $latitude = $site->getAttribute('latitude');
            $longitude = $site->getAttribute('longitude');

            $site->update($coordinates);
            $site->refresh();

            $updatedLatitude = $site->getAttribute('latitude');
            $updatedLongitude = $site->getAttribute('longitude');
            if ($updatedLatitude !== $latitude || $updatedLongitude !== $longitude) {
                DB::table('site_weather_forecasts')->where('site_id', $site->getKey())->delete();
            }

            return [
                'latitude' => $updatedLatitude === null ? null : (float) $updatedLatitude,
                'longitude' => $updatedLongitude === null ? null : (float) $updatedLongitude,
            ];
        });
    }

    /** @return array<string, mixed> */
    public function latest(UserId $user, int $siteId): array
    {
        $site = $this->scopeByOwnUser(Site::query(), $user)->findOrFail($siteId);
        $forecast = DB::table('site_weather_forecasts')->where('site_id', $site->getKey())->first();

        return self::decodeForecast($forecast);
    }

    public static function decodeForecast(?object $forecast): array
    {
        $success = $forecast->last_success_at ?? null;
        $failure = $forecast->last_failure_at ?? null;

        return [
            'timezone' => JapanTime::TIMEZONE,
            'hourly' => isset($forecast->hourly) ? json_decode($forecast->hourly, true, flags: JSON_THROW_ON_ERROR) : [],
            'last_success_at' => $success,
            'last_failure_at' => $failure,
            'last_fetch_succeeded' => $success === null && $failure === null ? null : $success > $failure,
        ];
    }

    public function refreshAll(): int
    {
        $failures = 0;
        $sites = Site::query()
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->whereExists(function (Builder $zones): void {
                $zones->select('zones.id')->from('zones')
                    ->whereColumn('zones.site_id', 'sites.id')
                    ->whereColumn('zones.user_id', 'sites.user_id')
                    ->where('zones.cultivation_type', Zone::ORCHID_CULTIVATION_TYPE);
            });

        foreach ($sites->lazyById() as $site) {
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
        $attempt = now(JapanTime::TIMEZONE)->format('Y-m-d H:i:s.u');
        try {
            $hourly = $this->client->forecast((string) $latitude, (string) $longitude);
        } catch (HttpClientException|TransferException|UnexpectedValueException) {
            $hourly = null;
        } catch (Throwable $exception) {
            report($exception);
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
