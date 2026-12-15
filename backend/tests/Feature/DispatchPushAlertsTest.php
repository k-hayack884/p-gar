<?php

namespace Tests\Feature;

use App\Application\UseCases\Orchid\AlertEvaluator;
use App\Domain\ValueObjects\UserId;
use App\Jobs\SendPushNotification;
use Carbon\CarbonImmutable;
use Database\Factories\UserFactory;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DispatchPushAlertsTest extends TestCase
{
    use RefreshDatabase;

    private int $user;

    private int $site;

    private array $windows = [];

    private array $seen = [];

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__.'/../Support/PushDispatchStubs.php';
        Queue::fake();
        $this->user = UserFactory::new()->create()->id;
        $this->site = DB::table('sites')->insertGetId(['user_id' => $this->user,
            'name' => 'garden']);
        $mock = Mockery::mock();
        $mock->shouldReceive('windowsFor')->andReturnUsing(function (UserId $user, CarbonImmutable $now) {
            $this->seen[] = $user->value;
            $this->assertSame('Asia/Tokyo', $now->timezoneName);

            return ['windows' => $user->value === $this->user ? $this->windows : [],
                'held' => [['site_id' => $this->site]]];
        });
        $this->app->instance(AlertEvaluator::class, $mock);
    }

    private function subscription(bool $inactive = false, ?int $owner = null): int
    {
        return DB::table('push_subscriptions')->insertGetId([
            'user_id' => $owner ?? $this->user,
            'endpoint' => '', 'p256dh' => '',
            'auth' => '',
            'deactivated_at' => $inactive ? '2026-12-01 01:00:00' : null,
        ]);
    }

    private function window(string $start, string $end = '16 12:00'): array
    {
        return ['site_id' => $this->site,
            'kind' => 'cold',
            'level' => 'danger',
            'window_start' => "2026-12-$start:00+09:00",
            'window_end' => "2026-12-$end:00+09:00",
            'due_on' => '2026-12-'.substr($start, 0, 2),
            'decision_source' => 'rule',
            'rule_version' => 'v1',
            'reason_codes' => ['cold'],
            'evidence_refs' => [1],
            'model_version' => null,
            'prompt_version' => null,
            'note' => null];
    }

    private function tick(string $time, array ...$windows): void
    {
        $this->travelTo(CarbonImmutable::parse("2026-12-$time", 'Asia/Tokyo')->utc());
        $this->windows = $windows;
        $this->artisan('orchid:dispatch-push-alerts')->assertSuccessful();
    }

    public function test_dispatches_once_per_active_subscription_and_only_extends_notified_end(): void
    {
        $other = UserFactory::new()->create()->id;
        $active = [$this->subscription(), $this->subscription()];
        $this->subscription(true);
        $this->subscription(false, $other);
        $this->tick('16 00:30', $this->window('16 00:00', '16 02:00'));
        $this->assertSame([$this->user, $other], $this->seen);
        $this->tick('16 01:00', $this->window('15 23:00', '16 05:00'));
        $this->tick('16 02:00', $this->window('16 08:00'));
        $this->assertDatabaseCount('push_alert_windows', 1);
        $this->assertDatabaseHas('push_alert_windows', ['window_start' => '2026-12-16 00:00:00',
            'window_end' => '2026-12-16 12:00:00',
            'notified_at' => '2026-12-16 00:30:00']);
        $rows = DB::table('push_deliveries')->orderBy('push_subscription_id')->get();
        $this->assertSame($active, $rows->pluck('push_subscription_id')->all());
        Queue::assertPushed(SendPushNotification::class, 2);
        foreach ($rows as $row) {
            $this->assertSame('pending', $row->status);
            $this->assertSame('2026-12-15 15:30:00', $row->next_attempt_at);
            Queue::assertPushed(SendPushNotification::class, fn ($job) => $job->deliveryId === $row->id && $job->afterCommit === true);
        }
    }

    public static function times(): array
    {
        return [
            ['15 21:59', '16 08:00', true],
            ['15 22:00', '16 04:01', false],
            ['15 22:00', '16 04:00', true],
            ['16 06:59', '16 13:00', false],
            ['16 07:00', '16 14:00', true],
        ];
    }

    #[DataProvider('times')]
    public function test_night_boundary(string $now, string $start, bool $immediate): void
    {
        $this->subscription();
        $w = $this->window($start, '16 18:00');
        $this->tick($now, $w);
        Queue::assertPushed(SendPushNotification::class, (int) $immediate);
        if (! $immediate) {
            $this->assertDatabaseHas('push_alert_windows', ['deliver_after' => '2026-12-16 07:00:00',
                'notified_at' => null]);
            $this->tick('16 07:00', $w);
            Queue::assertPushed(SendPushNotification::class, 1);
        }
    }

    public function test_pending_bounds_and_held_forecast(): void
    {
        $this->subscription();
        $this->tick('15 08:00', $this->window('16 10:00'));
        $this->assertDatabaseHas('push_alert_windows', ['notify_after' => '2026-12-15 10:00:00']);
        $this->tick('15 08:30', $this->window('16 09:00', '16 11:00'));
        $this->assertDatabaseHas('push_alert_windows', ['notify_after' => '2026-12-15 09:00:00',
            'window_start' => '2026-12-16 09:00:00',
            'window_end' => '2026-12-16 12:00:00']);
        $this->tick('15 09:00');
        Queue::assertNothingPushed();
        $this->tick('15 09:00', $this->window('16 10:00', '16 15:00'));
        Queue::assertPushed(SendPushNotification::class, 1);
    }

    public function test_inactive_or_missing_subscriptions_leave_distinct_windows_pending(): void
    {
        $a = $this->window('15 12:00', '15 13:00');
        $this->tick('15 10:00', $a);
        $this->subscription(true);
        $this->tick('15 11:00', $a, $this->window('15 16:01'), ['kind' => 'heat'] + $a);
        $this->assertSame(3, DB::table('push_alert_windows')->whereNull('notified_at')->count());
        $this->assertDatabaseCount('push_deliveries', 0);
        Queue::assertNothingPushed();
    }

    public function test_database_rejects_duplicate_start(): void
    {
        $this->tick('15 08:00', $this->window('16 10:00'));
        $row = (array) DB::table('push_alert_windows')->sole();
        unset($row['id']);
        $this->expectException(UniqueConstraintViolationException::class);
        DB::table('push_alert_windows')->insert($row);
    }

    public function test_forecast_bridges_pending_windows_and_advances_night_delivery(): void
    {
        $this->subscription();
        $this->tick('15 22:00', $this->window('16 05:00', '16 06:00'), $this->window('16 10:00'));
        $this->assertDatabaseCount('push_alert_windows', 2);
        Queue::assertNothingPushed();
        $this->tick('15 23:00', $this->window('16 04:00', '16 07:00'));
        $this->assertDatabaseCount('push_alert_windows', 1);
        $this->assertDatabaseHas('push_alert_windows', [
            'window_start' => '2026-12-16 04:00:00',
            'window_end' => '2026-12-16 12:00:00',
            'notified_at' => '2026-12-15 23:00:00',
        ]);
        Queue::assertPushed(SendPushNotification::class, 1);
    }

    public function test_separates_sites_and_ignores_another_users_site(): void
    {
        $other = UserFactory::new()->create();
        $site = DB::table('sites')->insertGetId(['user_id' => $this->user, 'name' => 'second']);
        $foreign = DB::table('sites')->insertGetId(['user_id' => $other->id, 'name' => 'foreign']);
        $a = $this->window('16 01:00');
        $this->tick('15 12:00', $a, ['site_id' => $site] + $a, ['site_id' => $foreign] + $a);
        $this->assertSame([$this->site, $site], DB::table('push_alert_windows')->orderBy('site_id')->pluck('site_id')->all());
    }
}
