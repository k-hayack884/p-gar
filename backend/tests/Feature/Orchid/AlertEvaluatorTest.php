<?php

namespace Tests\Feature\Orchid;

use App\Application\Services\Orchid\AlertDecisionClient;
use App\Application\UseCases\Orchid\AlertEvaluator;
use App\Domain\ValueObjects\UserId;
use App\Infrastructure\Models\Plant;
use App\Infrastructure\Models\Site;
use App\Infrastructure\Models\Zone;
use Carbon\CarbonImmutable;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

final class AlertEvaluatorTest extends TestCase
{
    use RefreshDatabase;

    private UserId $user;

    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->user = new UserId(UserFactory::new()->create()->getKey());
        $this->now = CarbonImmutable::parse('2026-12-14 14:00:00', 'UTC');
    }

    public function test_groups_danger_windows_and_passes_rule_evidence_to_ai(): void
    {
        $site = $this->site($this->user);
        $this->place($site, 'lycaste', 'outdoor_part_sun');
        $this->place($site, 'lycaste', 'outdoor_shade');
        $this->forecast($site, ['2026-12-15T00:00' => 6, '2026-12-15T01:00' => 38, '2026-12-15T02:00' => 39]);

        $client = Mockery::mock(AlertDecisionClient::class);
        $client->shouldReceive('decide')->twice()
            ->with(Mockery::on(static fn (array $candidate): bool => $candidate['level'] === 'danger' && count($candidate['evidence_refs']) >= 2))
            ->andReturn(['decision' => 'notify', 'model_version' => 'model-a', 'prompt_version' => 'prompt-a',
                'urgency' => 'high', 'reason_codes' => [], 'evidence_refs' => []]);
        $this->instance(AlertDecisionClient::class, $client);

        $result = $this->app->make(AlertEvaluator::class)->windowsFor($this->user, $this->now);
        $this->assertSame([], $result['held']);
        $windows = array_column($result['windows'], null, 'kind');
        $this->assertCount(2, $result['windows']);
        $this->assertSame('2026-12-15T00:00:00+09:00', $windows['cold']['window_start']);
        $this->assertSame('2026-12-15T03:00:00+09:00', $windows['heat']['window_end']);
        $this->assertSame('数値の資料なし', $windows['heat']['note']);
        $this->assertSame(['no_numerical_source'], $windows['heat']['reason_codes']);
        foreach ($windows as $window) {
            $this->assertEqualsCanonicalizing([
                'site_id', 'kind', 'level', 'window_start', 'window_end', 'due_on', 'evidence_refs',
                'reason_codes', 'note', 'decision_source', 'rule_version', 'model_version', 'prompt_version',
            ], array_keys($window));
            $this->assertSame($site->getKey(), $window['site_id']);
            $this->assertSame('2026-12-15', $window['due_on']);
            $this->assertSame('rule+ai', $window['decision_source']);
            $this->assertSame('model-a', $window['model_version']);
            $this->assertSame('prompt-a', $window['prompt_version']);
        }
    }

    public function test_excludes_foreign_sites_indoor_placements_and_cymbidium_heat_and_reports_unusable_weather(): void
    {
        $foreign = $this->site(new UserId(UserFactory::new()->create()->getKey()));
        $this->place($foreign, 'lycaste', 'outdoor_shade');
        $this->forecast($foreign, ['2026-12-15T00:00' => 39]);

        $site = $this->site($this->user);
        $this->place($site, 'lycaste', 'indoor');
        $this->place($site, 'cymbidium', 'outdoor_shade');
        $this->forecast($site, ['2026-12-15T00:00' => 39]);

        $stale = $this->site($this->user);
        $staleZone = $this->place($stale, 'phalaenopsis', 'outdoor_shade');
        $this->forecast($stale, ['2026-12-15T00:00' => 1], '2026-12-14 19:59:59');
        $missing = $this->site($this->user);
        $missingZone = $this->place($missing, 'phalaenopsis', 'outdoor_shade');

        $client = Mockery::mock(AlertDecisionClient::class);
        $client->shouldReceive('decide')->andReturn(['decision' => 'hold']);
        $this->instance(AlertDecisionClient::class, $client);
        $result = $this->app->make(AlertEvaluator::class)->windowsFor($this->user, $this->now);
        $this->assertSame([], $result['windows']);
        $this->assertEqualsCanonicalizing([
            ['site_id' => $stale->getKey(), 'placement_id' => $staleZone->getKey(), 'reason_codes' => ['forecast_stale']],
            ['site_id' => $missing->getKey(), 'placement_id' => $missingZone->getKey(), 'reason_codes' => ['forecast_missing']],
        ], $result['held']);
    }

    public function test_missing_temperature_holds_without_emitting_a_window(): void
    {
        $site = $this->site($this->user);
        $zone = $this->place($site, 'cattleya', 'outdoor_shade');
        $this->forecast($site, ['2026-12-15T00:00' => null]);

        $result = $this->app->make(AlertEvaluator::class)->windowsFor($this->user, $this->now);

        $this->assertSame([], $result['windows']);
        $this->assertSame([
            ['site_id' => $site->getKey(), 'placement_id' => $zone->getKey(), 'reason_codes' => ['hours_missing']],
        ], $result['held']);
    }

    #[DataProvider('foreignOwnershipTables')]
    public function test_excludes_placements_with_inconsistent_ownership(string $table): void
    {
        $site = $this->site($this->user);
        $this->place($site, 'cattleya', 'outdoor_shade');
        $this->forecast($site, ['2026-12-15T00:00' => 0]);
        DB::table($table)->where('user_id', $this->user->value)
            ->update(['user_id' => UserFactory::new()->create()->getKey()]);

        $result = $this->app->make(AlertEvaluator::class)->windowsFor($this->user, $this->now);

        $this->assertSame(['windows' => [], 'held' => []], $result);
    }

    public static function foreignOwnershipTables(): array
    {
        return [['zones'], ['plants']];
    }

    #[DataProvider('aiOutcomes')]
    public function test_danger_window_fallback(string $outcome): void
    {
        $site = $this->site($this->user);
        $this->place($site, 'phalaenopsis', 'outdoor_shade');
        $this->forecast($site, ['2026-12-15T00:00' => 14]);
        if ($outcome !== 'unconfigured') {
            $client = Mockery::mock(AlertDecisionClient::class);
            $call = $client->shouldReceive('decide')->once();
            if ($outcome === 'exception') {
                $call->andThrow(new RuntimeException);
            } else {
                $call->andReturn(['decision' => $outcome, 'urgency' => null, 'reason_codes' => [],
                    'evidence_refs' => [], 'model_version' => null, 'prompt_version' => null]);
            }
            $this->instance(AlertDecisionClient::class, $client);
        }

        $result = $this->app->make(AlertEvaluator::class)->windowsFor($this->user, $this->now);
        if ($outcome === 'decline') {
            $this->assertSame([], $result['windows']);

            return;
        }
        $this->assertCount(1, $result['windows']);
        $window = $result['windows'][0];
        $this->assertSame('rule', $window['decision_source']);
        $this->assertSame(['ai_unavailable'], $window['reason_codes']);
        $this->assertNull($window['model_version']);
        $this->assertNull($window['prompt_version']);
    }

    public static function aiOutcomes(): array
    {
        return [['decline'], ['hold'], ['exception'], ['unconfigured']];
    }

    private function site(UserId $user): Site
    {
        return Site::query()->create(['user_id' => $user->value, 'name' => '拠点']);
    }

    private function place(Site $site, string $category, string $exposure): Zone
    {
        $zone = Zone::query()->create([
            'user_id' => $site->user_id, 'site_id' => $site->getKey(), 'name' => $exposure,
            'cultivation_type' => Zone::ORCHID_CULTIVATION_TYPE, 'exposure' => $exposure,
        ]);
        Plant::query()->create([
            'user_id' => $site->user_id, 'zone_id' => $zone->getKey(), 'category' => $category, 'name' => '蘭',
        ]);

        return $zone;
    }

    private function forecast(Site $site, array $temperatures, string $success = '2026-12-14 22:00:00'): void
    {
        $hourly = [];
        foreach ($temperatures as $time => $temperature) {
            $hourly[] = $temperature === null ? ['time' => $time] : ['time' => $time, 'temperature_2m' => $temperature];
        }
        DB::table('site_weather_forecasts')->insert([
            'site_id' => $site->getKey(), 'last_success_at' => $success,
            'hourly' => json_encode($hourly, JSON_THROW_ON_ERROR),
        ]);
    }
}
