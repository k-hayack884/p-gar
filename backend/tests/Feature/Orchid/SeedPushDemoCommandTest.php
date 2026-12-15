<?php

namespace Tests\Feature\Orchid;

use App\Application\UseCases\Orchid\AlertEvaluator;
use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Models\Site;
use Carbon\CarbonImmutable;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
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
        $this->artisan('orchid:seed-push-demo', ['--hold-ai' => true, '--password' => 'local-test-password'])
            ->expectsOutput('Verified one cold demo window with AI on hold.')
            ->assertSuccessful();

        $this->assertDatabaseHas('users', ['email' => 'demo@example.test']);
        $this->artisan('orchid:seed-push-demo', ['--clean' => true])->assertSuccessful();
        $this->assertDatabaseMissing('users', ['email' => 'demo@example.test']);
    }

    public function test_seeds_one_cold_window_and_only_cleans_demo_rows(): void
    {
        $this->app->instance('env', 'local');
        $this->freezeTime();
        $user = UserFactory::new()->create(['email' => 'demo@example.test']);
        $other = Site::query()->create(['user_id' => $user->id, 'name' => 'Other site']);

        $this->artisan('orchid:seed-push-demo')->assertSuccessful();
        $this->artisan('orchid:seed-push-demo')->assertSuccessful();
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
}
