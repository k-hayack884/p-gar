<?php

namespace Tests\Feature\Orchid;

use App\Application\UseCases\Orchid\AlertEvaluator;
use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Clients\GeminiAlertDecisionClient;
use App\Infrastructure\Models\Plant;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\User;
use Carbon\CarbonImmutable;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class SeedPushDemoCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_refuses_to_write_outside_local(): void
    {
        $this->artisan('orchid:seed-push-demo')->assertFailed();
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('sites', 0);
    }

    public function test_hold_ai_checks_the_window_without_external_calls_and_clean_removes_new_account(): void
    {
        $this->app->instance('env', 'local');
        $this->travelTo(CarbonImmutable::parse('2026-12-15 07:00:00', 'Asia/Tokyo'));
        config()->set([
            'orchid_alert_gemini.key' => 'fake-test-key',
            'orchid_alert_gemini.model' => 'test-model',
            'orchid_alert_gemini.prompt_version' => 'test-version',
        ]);
        $this->app->forgetInstance(GeminiAlertDecisionClient::class);
        Http::fake(['https://generativelanguage.googleapis.com/*' => Http::response([], 503)]);
        $this->assertTrue($this->app->make(GeminiAlertDecisionClient::class)->isConfigured());

        $this->artisan('orchid:seed-push-demo', ['--hold-ai' => true, '--password' => 'local-test-password'])
            ->expectsOutput('Verified one cold demo window with AI on hold.')
            ->assertSuccessful();

        Http::assertNothingSent();
        $user = User::query()->where('email', 'demo@example.test')->firstOrFail();
        $this->assertTrue(Hash::check('local-test-password', $user->password));
        $this->artisan('orchid:seed-push-demo', ['--clean' => true])->assertSuccessful();
        $this->assertDatabaseMissing('users', ['email' => 'demo@example.test']);
    }

    public function test_seeds_one_cold_window_and_only_cleans_demo_rows(): void
    {
        $this->app->instance('env', 'local');
        $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00:00', 'Asia/Tokyo'));
        $user = UserFactory::new()->create(['email' => 'demo@example.test']);
        $other = Site::query()->create(['user_id' => $user->id, 'name' => 'Other site']);

        $this->artisan('orchid:seed-push-demo')->assertSuccessful();
        $this->artisan('orchid:seed-push-demo', ['--password' => 'replacement'])->assertSuccessful();
        $this->assertSame($user->password, $user->fresh()->password);
        $this->assertDatabaseCount('sites', 2);
        $this->assertDatabaseCount('zones', 1);
        $this->assertDatabaseCount('plants', 1);
        $this->assertDatabaseCount('site_weather_forecasts', 1);

        $result = $this->app->make(AlertEvaluator::class)->windowsFor(new UserId($user->id), CarbonImmutable::now());
        $this->assertSame(['cold'], array_column($result['windows'], 'kind'));

        $this->artisan('orchid:seed-push-demo', ['--clean' => true])->assertSuccessful();
        $this->assertDatabaseHas('sites', ['id' => $other->id]);
        $this->assertDatabaseHas('users', ['id' => $user->id]);
        $this->assertDatabaseCount('sites', 1);
        $this->assertDatabaseCount('zones', 0);
        $this->assertDatabaseCount('plants', 0);
        $this->assertDatabaseCount('site_weather_forecasts', 0);
    }

    public function test_care_proposals_are_available_after_seeding(): void
    {
        $this->app->instance('env', 'local');
        $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00:00', 'Asia/Tokyo'));

        $this->artisan('orchid:seed-push-demo', ['--password' => 'local-test-password'])->assertSuccessful();

        $user = User::query()->where('email', 'demo@example.test')->firstOrFail();
        $plant = Plant::query()->where('user_id', $user->id)->sole();
        $this->actingAs($user)->getJson('/api/orchid/care-proposals')
            ->assertOk()
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.plant.id', $plant->id)
            ->assertJsonStructure(['items' => [['proposals' => ['watering', 'fertilizing', 'repotting', 'movement']]]]);
    }

    public function test_reseeding_replaces_legacy_forecast_and_preserves_password(): void
    {
        $this->app->instance('env', 'local');
        $this->travelTo(CarbonImmutable::parse('2026-12-15 12:00:00', 'Asia/Tokyo'));
        $this->artisan('orchid:seed-push-demo', ['--password' => 'local-test-password'])->assertSuccessful();

        $user = User::query()->where('email', 'demo@example.test')->firstOrFail();
        $site = Site::query()->where('user_id', $user->id)->sole();
        $plant = Plant::query()->where('user_id', $user->id)->sole();
        $forecast = DB::table('site_weather_forecasts')->where('site_id', $site->getKey());
        $legacyHours = array_map(
            static fn (array $hour): array => ['time' => $hour['time'], 'temperature_2m' => $hour['temperature_2m']],
            json_decode($forecast->value('hourly'), true, flags: JSON_THROW_ON_ERROR),
        );
        $forecast->update(['hourly' => json_encode($legacyHours, JSON_THROW_ON_ERROR)]);

        $this->artisan('orchid:seed-push-demo', ['--email' => $user->email, '--password' => 'replacement'])->assertSuccessful();

        $this->assertSame($user->password, $user->fresh()->password);
        $this->assertDatabaseCount('site_weather_forecasts', 1);
        $this->actingAs($user)->getJson('/api/orchid/care-proposals')
            ->assertOk()
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.plant.id', $plant->id);

        $hours = json_decode($forecast->value('hourly'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertCount(30, $hours);
        foreach ($hours as $hour) {
            $this->assertEqualsCanonicalizing(['time', 'temperature_2m', 'precipitation', 'relative_humidity_2m', 'wind_gusts_10m'], array_keys($hour));
            $this->assertSame(0, $hour['precipitation']);
        }
    }

    public function test_rejects_an_explicit_empty_password(): void
    {
        $this->app->instance('env', 'local');
        $this->artisan('orchid:seed-push-demo', ['--password' => ''])->assertFailed();

        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('sites', 0);
    }

    #[DataProvider('nightHours')]
    public function test_hold_ai_warns_during_night_hours(string $time): void
    {
        $this->app->instance('env', 'local');
        $this->travelTo(CarbonImmutable::parse('2026-12-15 '.$time, 'Asia/Tokyo'));

        $this->artisan('orchid:seed-push-demo', ['--hold-ai' => true])
            ->expectsOutput('夜間（22:00〜07:00）のため通知は保留される。07:00 以降にもう一度 seed してから dispatch すること')
            ->doesntExpectOutput('Verified one cold demo window with AI on hold.')
            ->assertSuccessful();
    }

    public static function nightHours(): array
    {
        return [['22:00:00'], ['06:59:59']];
    }

    public function test_clean_preserves_existing_account_without_references(): void
    {
        $this->app->instance('env', 'local');
        $user = UserFactory::new()->create(['email' => 'demo@example.test']);
        $this->artisan('orchid:seed-push-demo')->assertSuccessful();

        $this->artisan('orchid:seed-push-demo', ['--clean' => true])->assertSuccessful();

        $this->assertDatabaseHas('users', ['id' => $user->id]);
        $this->assertDatabaseCount('sites', 0);
    }

    public function test_clean_preserves_demo_account_with_a_session(): void
    {
        $this->app->instance('env', 'local');
        $this->artisan('orchid:seed-push-demo')->assertSuccessful();
        $user = User::query()->where('email', 'demo@example.test')->firstOrFail();
        DB::table('sessions')->insert([
            'id' => 'demo-session',
            'user_id' => $user->id,
            'payload' => '',
            'last_activity' => 0,
        ]);

        $this->artisan('orchid:seed-push-demo', ['--clean' => true])->assertSuccessful();

        $this->assertDatabaseHas('users', ['id' => $user->id]);
        $this->assertDatabaseHas('sessions', ['id' => 'demo-session', 'user_id' => $user->id]);
        $this->assertDatabaseCount('sites', 0);
    }

    public function test_clean_preserves_referenced_user_and_site_and_other_users_forecast(): void
    {
        $this->app->instance('env', 'local');
        $this->artisan('orchid:seed-push-demo')->assertSuccessful();
        $this->artisan('orchid:seed-push-demo', ['--email' => 'other@example.test'])->assertSuccessful();
        $user = User::query()->where('email', 'demo@example.test')->firstOrFail();
        $other = User::query()->where('email', 'other@example.test')->firstOrFail();
        $site = Site::query()->where('user_id', $user->id)->firstOrFail();
        $otherSite = Site::query()->where('user_id', $other->id)->firstOrFail();
        $subscription = DB::table('push_subscriptions')->insertGetId([
            'user_id' => $user->id,
            'endpoint' => 'https://example.test/push',
            'p256dh' => 'test',
            'auth' => 'test',
        ]);
        $window = DB::table('push_alert_windows')->insertGetId([
            'user_id' => $user->id,
            'site_id' => $site->getKey(),
            'kind' => 'cold',
            'level' => 'danger',
            'window_start' => '2026-12-16 04:00:00',
            'window_end' => '2026-12-16 08:00:00',
            'due_on' => '2026-12-16',
            'notify_after' => '2026-12-15 19:00:00',
            'decision_source' => 'rule',
            'rule_version' => 'test',
        ]);
        $delivery = DB::table('push_deliveries')->insertGetId([
            'alert_window_id' => $window,
            'push_subscription_id' => $subscription,
        ]);

        $this->artisan('orchid:seed-push-demo', ['--clean' => true])->assertSuccessful();

        $this->assertDatabaseHas('push_deliveries', ['id' => $delivery]);
        $this->assertDatabaseHas('push_alert_windows', ['id' => $window]);
        $this->assertDatabaseHas('push_subscriptions', ['id' => $subscription]);
        $this->assertDatabaseHas('users', ['id' => $user->id]);
        $this->assertDatabaseHas('users', ['id' => $other->id]);
        $this->assertDatabaseHas('sites', ['id' => $site->getKey()]);
        $this->assertDatabaseHas('sites', ['id' => $otherSite->getKey()]);
        $this->assertDatabaseHas('site_weather_forecasts', ['site_id' => $otherSite->getKey()]);
        $this->assertDatabaseMissing('site_weather_forecasts', ['site_id' => $site->getKey()]);
    }
}
