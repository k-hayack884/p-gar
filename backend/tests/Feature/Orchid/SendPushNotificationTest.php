<?php

namespace Tests\Feature\Orchid;

use App\Application\Services\Push\PushMessage;
use App\Application\Services\Push\PushRecipient;
use App\Application\Services\Push\PushResult;
use App\Application\Services\Push\PushSender;
use App\Application\Services\Push\PushUrgency;
use App\Jobs\SendPushNotification;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Queue\Job as QueueJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Monolog\Formatter\JsonFormatter;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\StreamHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use RuntimeException;
use stdClass;
use Tests\Support\ScriptedPushSender;
use Tests\TestCase;

class SendPushNotificationTest extends TestCase
{
    use RefreshDatabase;

    /** 12:00 UTC は 21:00 JST。 */
    private const NOW = '2026-12-15 12:00:00';

    private const ENDPOINT = 'https://push.example.test/send/SECRET-ENDPOINT-FRAGMENT-123';

    private const P256DH = 'SECRET-P256DH-FRAGMENT-456';

    private const AUTH = 'SECRET-AUTH-FRAGMENT-789';

    /** 先頭15文字（例外トレースが文字列引数を切り詰める長さ）を含む断片。 */
    private const SECRET_PREFIXES = ['https://push.ex', 'SECRET-P256DH-F', 'SECRET-AUTH-FRA'];

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::NOW);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $delivery
     * @param  array<string, mixed>  $window
     * @param  array<string, mixed>  $subscription
     * @return array{delivery: int, window: int, subscription: int, user: int, site: int}
     */
    private function seedDelivery(array $delivery = [], array $window = [], array $subscription = [], ?int $subscriptionUser = null): array
    {
        $user = UserFactory::new()->create()->id;
        $site = DB::table('sites')->insertGetId(['user_id' => $user, 'name' => 'site']);
        $windowId = DB::table('push_alert_windows')->insertGetId($window + [
            'user_id' => $user, 'site_id' => $site, 'kind' => 'cold', 'level' => 'danger',
            'window_start' => '2026-12-16 00:30:00', 'window_end' => '2026-12-16 06:00:00',
            'due_on' => '2026-12-16', 'notify_after' => '2026-12-15 00:30:00',
            'decision_source' => 'rule', 'rule_version' => 'v1',
            'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);
        $endpoint = self::ENDPOINT.'/'.++$this->sequence;
        $subscriptionId = DB::table('push_subscriptions')->insertGetId($subscription + [
            'user_id' => $subscriptionUser ?? $user, 'endpoint' => $endpoint,
            'endpoint_hash' => hash('sha256', $endpoint), 'p256dh' => self::P256DH, 'auth' => self::AUTH,
            'active' => 1, 'consecutive_failures' => 3, 'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);
        $deliveryId = DB::table('push_deliveries')->insertGetId($delivery + [
            'alert_window_id' => $windowId, 'push_subscription_id' => $subscriptionId,
            'status' => 'pending', 'attempts' => 0, 'next_attempt_at' => '2026-12-15 11:00:00',
            'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);

        return ['delivery' => $deliveryId, 'window' => $windowId, 'subscription' => $subscriptionId, 'user' => $user, 'site' => $site];
    }

    private function delivery(int $id): stdClass
    {
        return DB::table('push_deliveries')->where('id', $id)->first();
    }

    private function subscription(int $id): stdClass
    {
        return DB::table('push_subscriptions')->where('id', $id)->first();
    }

    private function useSender(PushSender $sender): PushSender
    {
        $this->app->instance(PushSender::class, $sender);

        return $sender;
    }

    private function sentSender(int $status = 201): ScriptedPushSender
    {
        return $this->useSender(new ScriptedPushSender(fn (): PushResult => PushResult::sent($status)));
    }

    private function resultSender(PushResult $result): ScriptedPushSender
    {
        return $this->useSender(new ScriptedPushSender(fn (): PushResult => $result));
    }

    private function runJob(int $deliveryId): void
    {
        SendPushNotification::dispatchSync($deliveryId);
    }

    /** release / fail の呼び出しを検証できる実行。 */
    private function runWithQueueJob(int $deliveryId, ?int $expectRelease, bool $expectFail = false): void
    {
        $queueJob = Mockery::mock(QueueJob::class);
        if ($expectRelease === null) {
            $queueJob->shouldNotReceive('release');
        } else {
            $queueJob->shouldReceive('release')->once()->with($expectRelease);
        }
        if ($expectFail) {
            $queueJob->shouldReceive('fail')->once();
        } else {
            $queueJob->shouldNotReceive('fail');
        }
        $job = new SendPushNotification($deliveryId);
        $job->setJob($queueJob);
        $this->app->call([$job, 'handle']);
    }

    public function test_sends_the_contract_payload_and_records_success(): void
    {
        $ids = $this->seedDelivery();
        $sender = $this->sentSender(201);

        $this->runJob($ids['delivery']);

        $this->assertCount(1, $sender->sent);
        $recipient = $sender->sent[0]['recipient'];
        $this->assertSame([self::ENDPOINT.'/1', self::P256DH, self::AUTH], [$recipient->endpoint, $recipient->p256dh, $recipient->auth]);
        $message = $sender->sent[0]['message'];
        $this->assertSame(
            ['v' => 1, 'kind' => 'move_required', 'due_on' => '2026-12-16', 'tag' => 'window:'.$ids['window'], 'url' => '/orchids'],
            json_decode($message->payload, true),
        );
        $this->assertLessThanOrEqual(220, strlen($message->payload));
        $this->assertMatchesRegularExpression('/\A[A-Za-z0-9_-]{1,32}\z/', $message->topic);
        $this->assertStringContainsString((string) $ids['window'], $message->topic);
        $this->assertSame(PushUrgency::High, $message->urgency);
        // 窓の終了 06:00 JST = 21:00 UTC（前日）まで9時間。
        $this->assertSame(32400, $message->ttlSeconds(Carbon::now()));

        $row = $this->delivery($ids['delivery']);
        $this->assertSame('sent', $row->status);
        $this->assertSame('2026-12-15 12:00:00', $row->sent_at);
        $this->assertSame(201, $row->last_status_code);
        $this->assertSame(0, $row->attempts);
        $subscription = $this->subscription($ids['subscription']);
        $this->assertSame('2026-12-15 12:00:00', $subscription->last_success_at);
        $this->assertSame(0, $subscription->consecutive_failures);
        $this->assertSame(1, $subscription->active);
    }

    public function test_due_on_is_the_start_date_when_the_window_ends_on_the_next_day(): void
    {
        $ids = $this->seedDelivery([], [
            'window_start' => '2026-12-16 23:00:00', 'window_end' => '2026-12-17 03:00:00', 'due_on' => '2026-12-16',
        ]);
        $sender = $this->sentSender();

        $this->runJob($ids['delivery']);

        $this->assertCount(1, $sender->sent);
        $this->assertSame('2026-12-16', json_decode($sender->sent[0]['message']->payload, true)['due_on']);
    }

    public function test_topics_differ_between_windows(): void
    {
        $first = $this->seedDelivery();
        $second = $this->seedDelivery();
        $sender = $this->sentSender();

        $this->runJob($first['delivery']);
        $this->runJob($second['delivery']);

        $this->assertNotSame($sender->sent[0]['message']->topic, $sender->sent[1]['message']->topic);
    }

    public function test_job_carries_only_the_delivery_id(): void
    {
        Queue::fake();
        $ids = $this->seedDelivery();

        SendPushNotification::dispatch($ids['delivery']);

        Queue::assertPushed(SendPushNotification::class, 1);
        Queue::assertPushed(SendPushNotification::class, fn (SendPushNotification $job): bool => $job->deliveryId === $ids['delivery']);
        $constructor = (new ReflectionClass(SendPushNotification::class))->getConstructor();
        $this->assertSame(['deliveryId'], array_map(fn ($p) => $p->getName(), $constructor->getParameters()));
        $this->assertSame('int', (string) $constructor->getParameters()[0]->getType());
        $serialized = serialize(new SendPushNotification($ids['delivery']));
        foreach (self::SECRET_PREFIXES as $secret) {
            $this->assertStringNotContainsString($secret, $serialized);
        }
        $this->assertSame(0, DB::table('push_deliveries')->where('status', '!=', 'pending')->count());
    }

    public function test_retry_until_is_the_window_end_and_tries_is_not_set(): void
    {
        $ids = $this->seedDelivery();
        $job = new SendPushNotification($ids['delivery']);

        $this->assertSame(Carbon::parse('2026-12-16 06:00:00', 'Asia/Tokyo')->getTimestamp(), $job->retryUntil()->getTimestamp());
        $this->assertFalse(property_exists($job, 'tries'));
        $this->assertGreaterThan(0, $job->timeout);
    }

    public function test_claim_is_one_conditional_update_before_any_other_query(): void
    {
        $ids = $this->seedDelivery();
        $this->sentSender();
        DB::enableQueryLog();

        $this->app->call([new SendPushNotification($ids['delivery']), 'handle']);

        $first = DB::getQueryLog()[0]['query'];
        DB::disableQueryLog();
        $grammar = DB::connection()->getQueryGrammar();
        $this->assertStringStartsWith('update '.$grammar->wrapTable('push_deliveries').' set '.$grammar->wrap('status').' = ?', $first);
        $this->assertStringContainsString($grammar->wrap('status').' = ?', $first);
    }

    /** @return array<string, array{string, ?string}> */
    public static function notDue(): array
    {
        return [
            'one second ahead' => ['pending', '2026-12-15 12:00:01'],
            'JST wall time ahead of UTC' => ['pending', '2026-12-15 20:00:00'],
        ];
    }

    #[DataProvider('notDue')]
    public function test_a_delivery_that_is_not_due_is_not_sent(string $status, string $next): void
    {
        $ids = $this->seedDelivery(['status' => $status, 'next_attempt_at' => $next]);
        $sender = $this->sentSender();

        $this->runJob($ids['delivery']);

        $this->assertCount(0, $sender->sent);
        $row = $this->delivery($ids['delivery']);
        $this->assertSame('pending', $row->status);
        $this->assertNull($row->claimed_at);
    }

    public function test_due_boundaries_send(): void
    {
        $exact = $this->seedDelivery(['next_attempt_at' => '2026-12-15 12:00:00']);
        $unscheduled = $this->seedDelivery(['next_attempt_at' => null]);
        $sender = $this->sentSender();

        $this->runJob($exact['delivery']);
        $this->runJob($unscheduled['delivery']);

        $this->assertCount(2, $sender->sent);
    }

    /** @return array<string, array{string}> */
    public static function terminalStatuses(): array
    {
        return ['sent' => ['sent'], 'expired' => ['expired'], 'failed' => ['failed'], 'skipped' => ['skipped']];
    }

    #[DataProvider('terminalStatuses')]
    public function test_a_finished_delivery_is_never_sent_again(string $status): void
    {
        $ids = $this->seedDelivery(['status' => $status]);
        $sender = $this->sentSender();

        $this->runWithQueueJob($ids['delivery'], null);

        $this->assertCount(0, $sender->sent);
        $this->assertSame($status, $this->delivery($ids['delivery'])->status);
    }

    public function test_a_claimed_delivery_is_reclaimed_only_after_the_timeout_and_margin(): void
    {
        $stale = $this->seedDelivery(['status' => 'sending', 'claimed_at' => '2026-12-15 11:58:29']);
        $edge = $this->seedDelivery(['status' => 'sending', 'claimed_at' => '2026-12-15 11:58:30']);
        $fresh = $this->seedDelivery(['status' => 'sending', 'claimed_at' => '2026-12-15 11:59:30']);
        $jstTrap = $this->seedDelivery(['status' => 'sending', 'claimed_at' => '2026-12-15 20:00:00']);
        $sender = $this->sentSender();

        $this->runJob($stale['delivery']);
        $this->assertCount(1, $sender->sent);
        $this->assertSame('sent', $this->delivery($stale['delivery'])->status);

        $this->runJob($edge['delivery']);
        $this->runJob($fresh['delivery']);
        $this->runJob($jstTrap['delivery']);
        $this->assertCount(1, $sender->sent);
        foreach ([$edge, $fresh, $jstTrap] as $ids) {
            $this->assertSame('sending', $this->delivery($ids['delivery'])->status);
        }
    }

    public function test_an_unclaimable_delivery_is_released_until_it_becomes_claimable(): void
    {
        $later = $this->seedDelivery(['next_attempt_at' => '2026-12-15 12:01:30']);
        $busy = $this->seedDelivery(['status' => 'sending', 'claimed_at' => '2026-12-15 11:59:30']);
        $sender = $this->sentSender();

        $this->runWithQueueJob($later['delivery'], 90);
        $this->runWithQueueJob($busy['delivery'], 61);

        $this->assertCount(0, $sender->sent);
    }

    public function test_a_second_job_started_while_the_first_is_sending_does_not_send(): void
    {
        $ids = $this->seedDelivery();
        $sender = $this->useSender(new ScriptedPushSender(function () use ($ids): PushResult {
            $this->runJob($ids['delivery']);

            return PushResult::sent(201);
        }));

        $this->runJob($ids['delivery']);

        $this->assertCount(1, $sender->sent);
        $this->assertSame('sent', $this->delivery($ids['delivery'])->status);
    }

    public function test_a_job_that_lost_its_claim_does_not_overwrite_the_row(): void
    {
        $ids = $this->seedDelivery();
        $this->useSender(new ScriptedPushSender(function () use ($ids): PushResult {
            // 送信中に別のジョブが再取得した状態を作る。
            DB::table('push_deliveries')->where('id', $ids['delivery'])->update(['claimed_at' => '2026-12-15 12:00:05']);

            return PushResult::sent(201);
        }));

        $this->runJob($ids['delivery']);

        $row = $this->delivery($ids['delivery']);
        $this->assertSame('sending', $row->status);
        $this->assertSame('2026-12-15 12:00:05', $row->claimed_at);
        $this->assertNull($row->sent_at);
    }

    /** @return array<string, array{array<string, mixed>, array<string, mixed>}> */
    public static function skipCases(): array
    {
        return [
            'deactivated' => [[], ['deactivated_at' => '2026-12-15 11:00:00', 'deactivation_reason' => 'user']],
            'inactive flag' => [[], ['active' => 0]],
            'window ended one second ago' => [['window_end' => '2026-12-15 20:59:59'], []],
        ];
    }

    #[DataProvider('skipCases')]
    public function test_a_send_that_is_no_longer_valid_is_skipped(array $window, array $subscription): void
    {
        $ids = $this->seedDelivery([], $window, $subscription);
        $sender = $this->sentSender();

        $this->runJob($ids['delivery']);

        $this->assertCount(0, $sender->sent);
        $row = $this->delivery($ids['delivery']);
        $this->assertSame('skipped', $row->status);
        $this->assertSame(0, $row->attempts);
        $this->assertSame(3, $this->subscription($ids['subscription'])->consecutive_failures);
    }

    public function test_window_end_is_compared_as_jst_wall_time(): void
    {
        // 2026-12-15 15:00 UTC = 2026-12-16 00:00 JST。
        Carbon::setTestNow('2026-12-15 15:00:00');
        $open = $this->seedDelivery([], ['window_end' => '2026-12-16 00:00:00']);
        $ended = $this->seedDelivery([], ['window_end' => '2026-12-15 23:59:59']);
        $utcTrap = $this->seedDelivery([], ['window_end' => '2026-12-15 23:00:00']);
        $sender = $this->sentSender();

        $this->runJob($open['delivery']);
        $this->runJob($ended['delivery']);
        $this->runJob($utcTrap['delivery']);

        $this->assertCount(1, $sender->sent);
        $this->assertSame('sent', $this->delivery($open['delivery'])->status);
        $this->assertSame('skipped', $this->delivery($ended['delivery'])->status);
        $this->assertSame('skipped', $this->delivery($utcTrap['delivery'])->status);
    }

    public function test_a_subscription_of_another_owner_is_skipped(): void
    {
        $other = UserFactory::new()->create()->id;
        $ids = $this->seedDelivery([], [], [], $other);
        $sender = $this->sentSender();

        $this->runJob($ids['delivery']);

        $this->assertCount(0, $sender->sent);
        $this->assertSame('skipped', $this->delivery($ids['delivery'])->status);
    }

    public function test_a_missing_delivery_is_ignored(): void
    {
        $sender = $this->sentSender();

        $this->runJob(987654);

        $this->assertCount(0, $sender->sent);
    }

    /** @return array<string, array{int}> */
    public static function goneStatuses(): array
    {
        return ['410' => [410], '404' => [404]];
    }

    #[DataProvider('goneStatuses')]
    public function test_gone_endpoint_deactivates_the_subscription(int $status): void
    {
        $ids = $this->seedDelivery();
        $this->resultSender(PushResult::expired($status));

        $this->runWithQueueJob($ids['delivery'], null);

        $row = $this->delivery($ids['delivery']);
        $this->assertSame('failed', $row->status);
        $this->assertSame($status, $row->last_status_code);
        $subscription = $this->subscription($ids['subscription']);
        $this->assertSame(0, $subscription->active);
        $this->assertSame('2026-12-15 12:00:00', $subscription->deactivated_at);
        $this->assertSame('expired', $subscription->deactivation_reason);
        $this->assertNull($subscription->endpoint_hash);
        $this->assertSame($status, $subscription->last_status_code);
        $this->assertSame('2026-12-15 12:00:00', $subscription->last_failure_at);
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function replacedDuringSend(): array
    {
        return [
            'new keys' => [['p256dh' => 'REPLACED-P256DH']],
            'new endpoint' => [['endpoint_hash' => 'REPLACED-HASH']],
        ];
    }

    #[DataProvider('replacedDuringSend')]
    public function test_a_replaced_subscription_is_not_deactivated(array $change): void
    {
        $ids = $this->seedDelivery();
        $this->useSender(new ScriptedPushSender(function () use ($ids, $change): PushResult {
            DB::table('push_subscriptions')->where('id', $ids['subscription'])->update($change);

            return PushResult::expired(410);
        }));

        $this->runJob($ids['delivery']);

        $subscription = $this->subscription($ids['subscription']);
        $this->assertSame(1, $subscription->active);
        $this->assertNull($subscription->deactivated_at);
        $this->assertNull($subscription->deactivation_reason);
        $this->assertSame('failed', $this->delivery($ids['delivery'])->status);
    }

    public function test_a_subscription_deleted_during_the_send_ends_quietly(): void
    {
        $ids = $this->seedDelivery();
        $this->useSender(new ScriptedPushSender(function () use ($ids): PushResult {
            DB::table('push_subscriptions')->where('id', $ids['subscription'])->delete();

            return PushResult::expired(410);
        }));

        $this->runJob($ids['delivery']);

        $this->assertNull(DB::table('push_subscriptions')->where('id', $ids['subscription'])->first());
    }

    public function test_a_gone_endpoint_leaves_other_subscriptions_untouched(): void
    {
        $ids = $this->seedDelivery();
        $other = $this->seedDelivery();
        $otherBefore = $this->subscription($other['subscription']);
        $this->resultSender(PushResult::expired(410));

        $this->runJob($ids['delivery']);

        $this->assertSame(0, $this->subscription($ids['subscription'])->active);
        $this->assertEquals($otherBefore, $this->subscription($other['subscription']));
        $this->assertSame('pending', $this->delivery($other['delivery'])->status);
    }

    public function test_the_gone_update_rereads_the_subscription_by_id_under_a_row_lock_inside_the_transaction(): void
    {
        $ids = $this->seedDelivery();
        $this->resultSender(PushResult::expired(410));
        $baseLevel = DB::transactionLevel();
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            if (str_contains($query->sql, 'push_subscriptions')) {
                $queries[] = ['sql' => $query->sql, 'bindings' => $query->bindings, 'level' => DB::transactionLevel()];
            }
        });

        $this->runJob($ids['delivery']);

        $updateAt = null;
        foreach ($queries as $i => $query) {
            if (str_starts_with($query['sql'], 'update')) {
                $updateAt = $i;
            }
        }
        $this->assertNotNull($updateAt, 'The subscription was never updated.');
        $this->assertGreaterThan(0, $updateAt);
        $reread = $queries[$updateAt - 1];
        $this->assertStringStartsWith('select', $reread['sql']);
        $this->assertContains($ids['subscription'], $reread['bindings']);
        // lockForUpdate を持たない文法（SQLite）では接尾辞が空になり、MySQL では ' for update' になる。
        $plain = DB::table('push_subscriptions')->where('id', '=', 1)->limit(1);
        $lockSuffix = substr($plain->clone()->lockForUpdate()->toSql(), strlen($plain->toSql()));
        $this->assertTrue(str_ends_with($reread['sql'], $lockSuffix), 'The re-read must carry the lock clause: '.$reread['sql']);
        $this->assertSame($baseLevel + 1, $reread['level']);
        $this->assertSame($baseLevel + 1, $queries[$updateAt]['level']);
    }

    /** @return array<string, array{int}> */
    public static function exceptionAttempts(): array
    {
        return ['first attempt' => [0], 'last attempt' => [4]];
    }

    #[DataProvider('exceptionAttempts')]
    public function test_an_exception_from_the_sender_does_not_count_against_the_subscription(int $attempts): void
    {
        $ids = $this->seedDelivery(['attempts' => $attempts]);
        $before = $this->subscription($ids['subscription']);
        $this->useSender(new ScriptedPushSender(fn () => throw new RuntimeException('transport exploded')));
        $lastAttempt = $attempts === SendPushNotification::MAX_ATTEMPTS - 1;

        try {
            $this->runWithQueueJob($ids['delivery'], $lastAttempt ? null : 60, expectFail: $lastAttempt);
            $this->fail('The exception must reach the queue worker.');
        } catch (RuntimeException $e) {
            $this->assertSame('transport exploded', $e->getMessage());
        }

        $subscription = $this->subscription($ids['subscription']);
        $this->assertSame(3, $subscription->consecutive_failures);
        $this->assertEquals($before, $subscription);
    }

    public function test_a_temporary_failure_goes_back_to_pending_with_exponential_wait(): void
    {
        $ids = $this->seedDelivery();
        $this->resultSender(PushResult::retry(503));

        $this->runWithQueueJob($ids['delivery'], 60);

        $row = $this->delivery($ids['delivery']);
        $this->assertSame('pending', $row->status);
        $this->assertSame(1, $row->attempts);
        $this->assertSame('2026-12-15 12:01:00', $row->next_attempt_at);
        $this->assertNull($row->claimed_at);
        $this->assertSame(503, $row->last_status_code);
        $this->assertNull($row->sent_at);
        $subscription = $this->subscription($ids['subscription']);
        $this->assertSame(4, $subscription->consecutive_failures);
        $this->assertSame('2026-12-15 12:00:00', $subscription->last_failure_at);
        $this->assertSame(503, $subscription->last_status_code);
        $this->assertSame(1, $subscription->active);
    }

    /** @return array<string, array{int, ?int, int}> */
    public static function waits(): array
    {
        return [
            'second attempt' => [1, null, 120],
            'fourth attempt' => [3, null, 480],
            'retry-after longer' => [0, 300, 300],
            'retry-after shorter' => [0, 5, 60],
            'retry-after capped' => [0, 100000, 3600],
        ];
    }

    #[DataProvider('waits')]
    public function test_wait_grows_and_honours_retry_after(int $attempts, ?int $retryAfter, int $expected): void
    {
        $ids = $this->seedDelivery(['attempts' => $attempts]);
        $this->resultSender(PushResult::retry(429, $retryAfter));

        $this->runWithQueueJob($ids['delivery'], $expected);

        $row = $this->delivery($ids['delivery']);
        $this->assertSame($attempts + 1, $row->attempts);
        $this->assertSame(Carbon::now()->addSeconds($expected)->format('Y-m-d H:i:s'), $row->next_attempt_at);
    }

    public function test_the_attempt_limit_fails_the_delivery(): void
    {
        $ids = $this->seedDelivery(['attempts' => 4]);
        $this->resultSender(PushResult::retry(503));

        $this->runWithQueueJob($ids['delivery'], null);

        $row = $this->delivery($ids['delivery']);
        $this->assertSame('failed', $row->status);
        $this->assertSame(5, $row->attempts);
    }

    public function test_a_retry_after_the_window_end_expires_the_delivery(): void
    {
        // 窓は 21:00:30 JST まで。次の試行は 21:01:00 JST で窓の外。
        $ids = $this->seedDelivery([], ['window_end' => '2026-12-15 21:00:30']);
        $this->resultSender(PushResult::retry(503));

        $this->runWithQueueJob($ids['delivery'], null);

        $row = $this->delivery($ids['delivery']);
        $this->assertSame('expired', $row->status);
        $this->assertSame(1, $row->attempts);
    }

    public function test_a_retry_that_lands_exactly_on_the_window_end_is_kept(): void
    {
        $ids = $this->seedDelivery([], ['window_end' => '2026-12-15 21:01:00']);
        $this->resultSender(PushResult::retry(503));

        $this->runWithQueueJob($ids['delivery'], 60);

        $this->assertSame('pending', $this->delivery($ids['delivery'])->status);
    }

    public function test_a_resend_after_the_wait_succeeds(): void
    {
        $ids = $this->seedDelivery();
        $this->resultSender(PushResult::retry(503));
        $this->runJob($ids['delivery']);
        $sender = $this->sentSender();

        $this->runJob($ids['delivery']);
        $this->assertCount(0, $sender->sent);

        Carbon::setTestNow('2026-12-15 12:01:00');
        $this->runJob($ids['delivery']);

        $this->assertCount(1, $sender->sent);
        $row = $this->delivery($ids['delivery']);
        $this->assertSame('sent', $row->status);
        $this->assertSame(1, $row->attempts);
        $this->assertSame('2026-12-15 12:01:00', $row->sent_at);
        $this->assertSame(0, $this->subscription($ids['subscription'])->consecutive_failures);
    }

    public function test_a_permanent_failure_ends_the_delivery(): void
    {
        $ids = $this->seedDelivery();
        $this->resultSender(PushResult::failed(400));

        $this->runWithQueueJob($ids['delivery'], null);

        $row = $this->delivery($ids['delivery']);
        $this->assertSame('failed', $row->status);
        $this->assertSame(400, $row->last_status_code);
        $this->assertSame(1, $row->attempts);
        $subscription = $this->subscription($ids['subscription']);
        $this->assertSame(4, $subscription->consecutive_failures);
        $this->assertSame(1, $subscription->active);
    }

    /** @return array<string, array{PushResult}> */
    public static function senderProblems(): array
    {
        return ['auth error' => [PushResult::authError(403)], 'not configured' => [PushResult::notConfigured()]];
    }

    #[DataProvider('senderProblems')]
    public function test_a_sender_side_problem_is_retried_and_does_not_blame_the_subscription(PushResult $result): void
    {
        $ids = $this->seedDelivery();
        $this->resultSender($result);

        $this->runWithQueueJob($ids['delivery'], 60);

        $row = $this->delivery($ids['delivery']);
        $this->assertSame('pending', $row->status);
        $this->assertSame(1, $row->attempts);
        $this->assertSame(3, $this->subscription($ids['subscription'])->consecutive_failures);
        $this->assertSame(1, $this->subscription($ids['subscription'])->active);
    }

    public function test_an_exception_from_the_sender_schedules_a_retry_and_is_rethrown(): void
    {
        $ids = $this->seedDelivery();
        $this->useSender(new ScriptedPushSender(fn () => throw new RuntimeException('transport exploded')));

        try {
            $this->runWithQueueJob($ids['delivery'], 60);
            $this->fail('The exception must reach the queue worker.');
        } catch (RuntimeException $e) {
            $this->assertSame('transport exploded', $e->getMessage());
        }

        $row = $this->delivery($ids['delivery']);
        $this->assertSame('pending', $row->status);
        $this->assertSame(1, $row->attempts);
        $this->assertSame('2026-12-15 12:01:00', $row->next_attempt_at);
    }

    public function test_an_exception_on_the_last_attempt_fails_the_delivery_and_the_job(): void
    {
        $ids = $this->seedDelivery(['attempts' => 4]);
        $this->useSender(new ScriptedPushSender(fn () => throw new RuntimeException('transport exploded')));

        $this->expectException(RuntimeException::class);
        try {
            $this->runWithQueueJob($ids['delivery'], null, expectFail: true);
        } finally {
            $this->assertSame('failed', $this->delivery($ids['delivery'])->status);
        }
    }

    public function test_the_failed_hook_closes_an_open_delivery_but_keeps_a_finished_one(): void
    {
        $open = $this->seedDelivery(['status' => 'sending', 'claimed_at' => '2026-12-15 11:59:00']);
        $done = $this->seedDelivery(['status' => 'sent']);

        (new SendPushNotification($open['delivery']))->failed(new RuntimeException('x'));
        (new SendPushNotification($done['delivery']))->failed(new RuntimeException('x'));

        $this->assertSame('failed', $this->delivery($open['delivery'])->status);
        $this->assertSame('sent', $this->delivery($done['delivery'])->status);
    }

    public function test_the_failed_hook_marks_a_delivery_expired_when_the_queue_gave_up_on_time(): void
    {
        $ids = $this->seedDelivery();

        (new SendPushNotification($ids['delivery']))->failed(new MaxAttemptsExceededException('x'));

        $this->assertSame('expired', $this->delivery($ids['delivery'])->status);
    }

    // ---- 秘密を出さない ----

    /**
     * 実際の queue:work で失敗させ、failed_jobs と Log::build の整形行（スタックトレース付き）を集める。
     *
     * @return array{failed: string, log: string}
     */
    private function failThroughTheWorker(PushSender $sender, string $formatter): array
    {
        $this->app->instance(PushSender::class, $sender);
        config(['queue.default' => 'database']);
        $stream = fopen('php://memory', 'w+');
        config([
            'logging.channels.probe' => [
                'driver' => 'monolog', 'handler' => StreamHandler::class, 'handler_with' => ['stream' => $stream],
                'formatter' => $formatter, 'formatter_with' => ['includeStacktraces' => true], 'level' => 'debug',
            ],
            'logging.default' => 'probe',
        ]);
        Log::forgetChannel('probe');
        $ids = $this->seedDelivery(['attempts' => 4]);

        SendPushNotification::dispatch($ids['delivery']);
        Artisan::call('queue:work', ['--once' => true, '--queue' => 'default', '--tries' => 1]);

        rewind($stream);
        $log = (string) stream_get_contents($stream);
        fclose($stream);
        $failed = DB::table('failed_jobs')->get();
        $this->assertCount(1, $failed, 'The job must end in failed_jobs.');

        return ['failed' => (string) json_encode($failed->all(), JSON_UNESCAPED_SLASHES), 'log' => $log];
    }

    /** @return array<string, array{class-string}> */
    public static function formatters(): array
    {
        return ['line' => [LineFormatter::class], 'json' => [JsonFormatter::class]];
    }

    #[DataProvider('formatters')]
    public function test_the_probe_sees_a_string_argument_in_a_trace(string $formatter): void
    {
        $sender = new class implements PushSender
        {
            public function send(PushRecipient $recipient, PushMessage $message): PushResult
            {
                return $this->explode($recipient->endpoint);
            }

            private function explode(string $endpoint): PushResult
            {
                throw new RuntimeException('transport exploded');
            }
        };

        $output = $this->failThroughTheWorker($sender, $formatter);

        $this->assertStringContainsString('https://push.ex', $output['failed']);
    }

    #[DataProvider('formatters')]
    public function test_a_job_that_fails_after_loading_the_subscription_leaks_nothing(string $formatter): void
    {
        $sender = new ScriptedPushSender(fn () => throw new RuntimeException('transport exploded'));

        $output = $this->failThroughTheWorker($sender, $formatter);

        $this->assertStringContainsString('transport exploded', $output['failed']);
        $this->assertStringContainsString('SendPushNotification', $output['failed']);
        foreach (self::SECRET_PREFIXES as $secret) {
            $this->assertStringNotContainsString($secret, $output['failed'], "failed_jobs leaked {$secret}");
            $this->assertStringNotContainsString($secret, $output['log'], "log leaked {$secret}");
        }
        $this->assertStringNotContainsString('push.example.test', $output['failed'].$output['log']);
    }

    public function test_a_thrown_exception_string_leaks_nothing(): void
    {
        $ids = $this->seedDelivery(['attempts' => 4]);
        $this->useSender(new ScriptedPushSender(fn () => throw new RuntimeException('transport exploded')));

        try {
            $this->runWithQueueJob($ids['delivery'], null, expectFail: true);
            $this->fail('expected exception');
        } catch (RuntimeException $e) {
            foreach (self::SECRET_PREFIXES as $secret) {
                $this->assertStringNotContainsString($secret, (string) $e);
            }
        }
    }

    public function test_the_job_writes_no_log_line_on_the_normal_paths(): void
    {
        $ids = $this->seedDelivery();
        $retry = $this->seedDelivery();
        $gone = $this->seedDelivery();
        Log::spy();
        $this->resultSender(PushResult::sent(201));
        $this->runJob($ids['delivery']);
        $this->resultSender(PushResult::retry(503));
        $this->runWithQueueJob($retry['delivery'], 60);
        $this->resultSender(PushResult::expired(410));
        $this->runJob($gone['delivery']);

        foreach (['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'] as $level) {
            Log::shouldNotHaveReceived($level);
        }
    }
}
