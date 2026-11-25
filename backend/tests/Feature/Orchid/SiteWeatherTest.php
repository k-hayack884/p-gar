<?php

namespace Tests\Feature\Orchid;

use App\Application\UseCases\Orchid\SiteWeather;
use App\Infrastructure\Models\Plant;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\User;
use App\Infrastructure\Models\Zone;
use Database\Factories\UserFactory;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request as GuzzleRequest;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class SiteWeatherTest extends TestCase
{
    use RefreshDatabase;

    private const COMMAND = 'orchid:fetch-site-weather';

    private User $owner;

    private Site $site;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        $this->owner = UserFactory::new()->create();
        $this->site = $this->createSite(['latitude' => 35.625, 'longitude' => 139.75]);
        $this->createZone($this->site);
    }

    public function test_coordinates_can_be_updated_and_cleared(): void
    {
        $this->actingAs($this->owner)
            ->patchJson($this->siteUrl().'/coordinates', ['latitude' => '-90', 'longitude' => 180])
            ->assertOk()->assertExactJson(['latitude' => -90, 'longitude' => 180]);
        $this->assertDatabaseHas('sites', ['id' => $this->site->getKey(), 'latitude' => -90, 'longitude' => 180]);

        $this->patchJson($this->siteUrl().'/coordinates', ['latitude' => null])
            ->assertOk()->assertExactJson(['latitude' => null, 'longitude' => 180]);
        $this->assertDatabaseHas('sites', ['id' => $this->site->getKey(), 'latitude' => null, 'longitude' => 180]);
    }

    #[DataProvider('coordinateChanges')]
    public function test_coordinates_invalidate_forecast_only_when_changed(array $coordinates, bool $changed): void
    {
        Http::fake(['https://api.open-meteo.com/v1/forecast*' => Http::sequence()
            ->push($this->payload())
            ->push([], 500)]);

        $this->freezeTime(function () use ($coordinates, $changed): void {
            $success = now('Asia/Tokyo')->format('Y-m-d H:i:s.u');
            $this->artisan(self::COMMAND)->assertSuccessful();
            $this->travel(1)->hours();
            $this->artisan(self::COMMAND)->assertFailed();
            $failure = now('Asia/Tokyo')->format('Y-m-d H:i:s.u');

            $this->actingAs($this->owner)
                ->patchJson($this->siteUrl().'/coordinates', $coordinates)->assertOk();

            $response = $this->getJson($this->siteUrl().'/weather')->assertOk()
                ->assertJsonPath('last_success_at', $changed ? null : $success)
                ->assertJsonPath('last_failure_at', $changed ? null : $failure)
                ->assertJsonPath('last_fetch_succeeded', $changed ? null : false);

            if ($changed) {
                $response->assertJsonPath('hourly', []);
                $this->assertDatabaseCount('site_weather_forecasts', 0);
            } else {
                $response->assertJsonPath('hourly.0.temperature_2m', 11.5);
            }
        });
    }

    /** @return array<string, array{array<string, string|int|null>, bool}> */
    public static function coordinateChanges(): array
    {
        return [
            'latitude changed' => [['latitude' => 36], true],
            'latitude cleared' => [['latitude' => null], true],
            'same latitude' => [['latitude' => '35.625000'], false],
            'longitude only changed' => [['longitude' => 140], true],
            'latitude and longitude round to the stored values' => [['latitude' => '35.6250004', 'longitude' => '139.7500004'], false],
        ];
    }

    public function test_invalid_coordinates_are_rejected(): void
    {
        foreach ([
            ['latitude' => 90.01, 'longitude' => -180.01],
            ['latitude' => 'north', 'longitude' => 'east'],
        ] as $coordinates) {
            $this->actingAs($this->owner)->patchJson($this->siteUrl().'/coordinates', $coordinates)
                ->assertUnprocessable()->assertJsonValidationErrors(['latitude', 'longitude']);
        }

        $this->assertDatabaseHas('sites', ['id' => $this->site->getKey(), 'latitude' => 35.625, 'longitude' => 139.75]);
    }

    public function test_weather_and_coordinates_require_site_ownership(): void
    {
        $this->getJson($this->siteUrl().'/weather')->assertUnauthorized();
        $this->patchJson($this->siteUrl().'/coordinates', ['latitude' => 0])->assertUnauthorized();

        $this->actingAs(UserFactory::new()->create());
        $this->getJson($this->siteUrl().'/weather')->assertNotFound();
        $this->patchJson($this->siteUrl().'/coordinates', ['latitude' => 0])->assertNotFound();
    }

    public function test_command_fetches_once_per_configured_site_and_shares_the_forecast(): void
    {
        $this->createZone($this->createSite([]));
        $this->createZone($this->createSite(['longitude' => 10]));
        $zone = $this->createZone($this->site);
        $plants = collect(['株1', '株2'])->map(fn (string $name) => Plant::query()->create([
            'zone_id' => $zone->getKey(),
            'user_id' => $this->owner->getKey(),
            'name' => $name,
            'category' => 'orchid',
        ]));
        Http::fake(['https://api.open-meteo.com/v1/forecast*' => Http::response($this->payload())]);

        $this->freezeTime(function (): void {
            $this->artisan(self::COMMAND)->assertSuccessful();
            $this->actingAs($this->owner)->getJson($this->siteUrl().'/weather')
                ->assertOk()
                ->assertJsonPath('timezone', 'Asia/Tokyo')
                ->assertJsonPath('last_success_at', now('Asia/Tokyo')->format('Y-m-d H:i:s.u'))
                ->assertJsonPath('last_failure_at', null)
                ->assertJsonPath('last_fetch_succeeded', true)
                ->assertJsonPath('hourly.0.time', '2026-11-25T10:00')
                ->assertJsonPath('hourly.0.temperature_2m', 11.5)
                ->assertJsonPath('hourly.0.precipitation', 0.2)
                ->assertJsonPath('hourly.0.relative_humidity_2m', 72)
                ->assertJsonPath('hourly.0.wind_gusts_10m', 18.2);
        });

        foreach ($plants as $plant) {
            $siteId = Zone::query()->findOrFail((int) $plant->getAttribute('zone_id'))->getAttribute('site_id');
            $this->getJson("/api/orchid/sites/{$siteId}/weather")->assertJsonPath('hourly.0.temperature_2m', 11.5);
        }

        $this->assertDatabaseCount('site_weather_forecasts', 1);
        Http::assertSentCount(1);
        Http::assertSent(function (Request $request): bool {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return $request->method() === 'GET'
                && (float) $query['latitude'] === 35.625
                && (float) $query['longitude'] === 139.75
                && $query['hourly'] === 'temperature_2m,precipitation,relative_humidity_2m,wind_gusts_10m'
                && $query['timezone'] === 'Asia/Tokyo';
        });
    }

    #[DataProvider('failures')]
    public function test_failed_fetch_preserves_the_last_successful_forecast(string $failure): void
    {
        $this->actingAs($this->owner)->getJson($this->siteUrl().'/weather')
            ->assertOk()->assertJsonPath('last_fetch_succeeded', null);

        $calls = 0;
        Http::fake(['https://api.open-meteo.com/v1/forecast*' => function (Request $request) use ($failure, &$calls) {
            if (++$calls === 1) {
                return Http::response($this->payload());
            }

            return match ($failure) {
                'connection' => (Http::failedConnection())($request),
                'http' => Http::response([], 500),
                'json' => Http::response('{'),
                'series' => Http::response(['hourly' => ['time' => ['2026-11-25T10:00']]]),
                'length' => Http::response($this->payload(['temperature_2m' => [11.5, 12.1, 13.4]])),
                'null' => Http::response($this->payload(['temperature_2m' => [11.5, null]])),
                'empty' => Http::response($this->payload(array_fill_keys(array_keys($this->payload()['hourly']), []))),
                'unordered' => Http::response($this->payload(['time' => ['2026-11-25T11:00', '2026-11-25T10:00']])),
                default => throw new \LogicException('Unexpected test case'),
            };
        }]);

        $this->freezeTime(function (): void {
            $success = now('Asia/Tokyo')->format('Y-m-d H:i:s.u');
            $this->artisan(self::COMMAND)->assertSuccessful();
            $this->travel(1)->hours();
            $this->artisan(self::COMMAND)->assertFailed();
            $this->getJson($this->siteUrl().'/weather')->assertOk()
                ->assertJsonPath('last_success_at', $success)
                ->assertJsonPath('last_failure_at', now('Asia/Tokyo')->format('Y-m-d H:i:s.u'))
                ->assertJsonPath('last_fetch_succeeded', false)
                ->assertJsonPath('hourly.0.temperature_2m', 11.5);
        });
        $this->assertSame(2, $calls);
    }

    /** @return array<string, array{string}> */
    public static function failures(): array
    {
        return [
            'connection error' => ['connection'],
            'server error' => ['http'],
            'invalid JSON' => ['json'],
            'invalid series' => ['series'],
            'mismatched series length' => ['length'],
            'null reading' => ['null'],
            'empty series' => ['empty'],
            'unordered times' => ['unordered'],
        ];
    }

    public function test_transfer_failure_preserves_forecast_and_does_not_stop_other_sites(): void
    {
        $calls = 0;
        Http::fake(['https://api.open-meteo.com/v1/forecast*' => function (Request $request) use (&$calls) {
            if (++$calls === 2) {
                throw new RequestException('cURL error 56: receive failure', new GuzzleRequest('GET', $request->url()));
            }

            return Http::response($this->payload());
        }]);

        $this->freezeTime(function (): void {
            $success = now('Asia/Tokyo')->format('Y-m-d H:i:s.u');
            $this->artisan(self::COMMAND)->assertSuccessful();
            $other = $this->createSite(['latitude' => 40, 'longitude' => 140]);
            $this->createZone($other);
            $this->travel(1)->hours();
            $attempt = now('Asia/Tokyo')->format('Y-m-d H:i:s.u');

            $this->artisan(self::COMMAND)->assertFailed();
            $this->actingAs($this->owner)->getJson($this->siteUrl().'/weather')->assertOk()
                ->assertJsonPath('last_success_at', $success)
                ->assertJsonPath('last_failure_at', $attempt)
                ->assertJsonPath('last_fetch_succeeded', false)
                ->assertJsonPath('hourly.0.temperature_2m', 11.5);
            $this->getJson("/api/orchid/sites/{$other->getKey()}/weather")->assertOk()
                ->assertJsonPath('last_success_at', $attempt)
                ->assertJsonPath('last_fetch_succeeded', true);
        });

        $this->assertSame(3, $calls);
    }

    public function test_forecast_request_has_a_ten_second_timeout(): void
    {
        $timeouts = [];
        Http::fake(['https://api.open-meteo.com/v1/forecast*' => function (Request $request, array $options) use (&$timeouts) {
            $timeouts[] = $options['timeout'] ?? null;

            return Http::response($this->payload());
        }]);

        $this->artisan(self::COMMAND)->assertSuccessful();
        $this->assertSame([10], $timeouts);
    }

    public function test_weather_fetch_starts_only_after_an_orchid_zone_is_added(): void
    {
        $other = $this->createSite([]);
        $this->createZone($other, 'vegetable');
        $otherUrl = "/api/orchid/sites/{$other->getKey()}";
        $this->actingAs($this->owner)->patchJson("$otherUrl/coordinates", ['latitude' => 40, 'longitude' => 140])
            ->assertOk()->assertExactJson(['latitude' => 40, 'longitude' => 140]);
        Http::fake(['https://api.open-meteo.com/v1/forecast*' => Http::response($this->payload())]);

        $this->artisan(self::COMMAND)->assertSuccessful();
        Http::assertSentCount(1);
        $this->assertDatabaseHas('site_weather_forecasts', ['site_id' => $this->site->getKey()]);
        $this->assertDatabaseMissing('site_weather_forecasts', ['site_id' => $other->getKey()]);

        $this->createZone($other);
        $this->artisan(self::COMMAND)->assertSuccessful();
        Http::assertSentCount(3);
        $this->assertDatabaseHas('site_weather_forecasts', ['site_id' => $other->getKey()]);
    }

    public function test_forecast_ignores_sites_with_only_a_foreign_orchid_zone(): void
    {
        $site = $this->createSite(['latitude' => 40, 'longitude' => 140]);
        $this->createZone($site)->update(['user_id' => UserFactory::new()->create()->getKey()]);
        Http::fake(['https://api.open-meteo.com/v1/forecast*' => Http::response($this->payload())]);

        $this->artisan(self::COMMAND)->assertSuccessful();

        Http::assertSentCount(1);
        $this->assertDatabaseMissing('site_weather_forecasts', ['site_id' => $site->getKey()]);
    }

    public function test_forecast_is_discarded_if_coordinates_change_during_fetch(): void
    {
        Http::fake(['https://api.open-meteo.com/v1/forecast*' => function () {
            $this->site->update(['longitude' => 140]);

            return Http::response($this->payload());
        }]);

        $this->artisan(self::COMMAND)->assertSuccessful();
        Http::assertSentCount(1);
        $this->assertDatabaseMissing('site_weather_forecasts', ['site_id' => $this->site->getKey()]);
    }

    public function test_slower_forecast_cannot_overwrite_a_newer_success(): void
    {
        $calls = 0;
        $weather = app(SiteWeather::class);
        $newerAttempt = null;
        Http::fake(['https://api.open-meteo.com/v1/forecast*' => function () use ($weather, &$calls, &$newerAttempt) {
            if (++$calls === 1) {
                $this->travel(1)->seconds();
                $newerAttempt = now('Asia/Tokyo')->format('Y-m-d H:i:s.u');
                $this->assertSame(0, $weather->refreshAll());

                return Http::response($this->payload());
            }

            return Http::response($this->payload(['temperature_2m' => [15.5, 16.1]]));
        }]);

        $this->freezeTime(function () use ($weather, &$newerAttempt): void {
            $this->assertSame(0, $weather->refreshAll());
            Http::assertSentCount(2);
            $this->actingAs($this->owner)->getJson($this->siteUrl().'/weather')->assertOk()
                ->assertJsonPath('last_success_at', $newerAttempt)
                ->assertJsonPath('hourly.0.temperature_2m', 15.5);
        });
    }

    public function test_unexpected_fetch_exception_is_reported_and_recorded(): void
    {
        Exceptions::fake();
        $exception = new \LogicException('Unexpected forecast failure');
        Http::fake(['https://api.open-meteo.com/v1/forecast*' => static fn () => throw $exception]);

        $this->freezeTime(function (): void {
            $this->artisan(self::COMMAND)->assertFailed();
            $this->actingAs($this->owner)->getJson($this->siteUrl().'/weather')->assertOk()
                ->assertJsonPath('last_failure_at', now('Asia/Tokyo')->format('Y-m-d H:i:s.u'))
                ->assertJsonPath('last_success_at', null)
                ->assertJsonPath('last_fetch_succeeded', false)
                ->assertJsonPath('hourly', []);
        });
        Exceptions::assertReported(fn (\LogicException $reported): bool => $reported === $exception);
    }

    public function test_command_is_scheduled_hourly(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event) => str_contains($event->command ?? '', self::COMMAND));

        $this->assertCount(1, $events);
        $event = $events->first();
        $this->assertSame('0 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(55, $event->expiresAt);
    }

    /** @param array<string, int|float> $coordinates */
    private function createSite(array $coordinates): Site
    {
        return Site::query()->create(['user_id' => $this->owner->getKey(), 'name' => '拠点'] + $coordinates);
    }

    private function createZone(Site $site, string $cultivationType = Zone::ORCHID_CULTIVATION_TYPE): Zone
    {
        return Zone::query()->create([
            'site_id' => $site->getKey(),
            'user_id' => $this->owner->getKey(),
            'name' => '置き場',
            'cultivation_type' => $cultivationType,
        ]);
    }

    private function siteUrl(): string
    {
        return "/api/orchid/sites/{$this->site->getKey()}";
    }

    /**
     * @param  array<string, list<string|int|float|null>>  $overrides
     * @return array{hourly: array<string, list<string|int|float|null>>}
     */
    private function payload(array $overrides = []): array
    {
        return ['hourly' => $overrides + [
            'time' => ['2026-11-25T10:00', '2026-11-25T11:00'],
            'temperature_2m' => [11.5, 12.1],
            'precipitation' => [0.2, 0],
            'relative_humidity_2m' => [72, 71],
            'wind_gusts_10m' => [18.2, 16.1],
        ]];
    }
}
