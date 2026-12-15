<?php

namespace Tests\Feature\Orchid;

use App\Application\Services\Push\PushResult;
use App\Application\Services\Push\PushSender;
use App\Application\Services\Push\PushUrgency;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
use Tests\Support\ScriptedPushSender;
use Tests\TestCase;

class TestPushCommandTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = 'https://push.example.test/send/SECRET-ENDPOINT-FRAGMENT-123';

    private const P256DH = 'SECRET-P256DH-FRAGMENT-456';

    private const AUTH = 'SECRET-AUTH-FRAGMENT-789';

    private const SECRET_PREFIXES = ['https://push.ex', 'SECRET-P256DH-F', 'SECRET-AUTH-FRA', 'push.example.test'];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-15 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param array<string, mixed> $overrides */
    private function subscription(array $overrides = []): int
    {
        return DB::table('push_subscriptions')->insertGetId($overrides + [
            'user_id' => UserFactory::new()->create()->id, 'endpoint' => self::ENDPOINT,
            'endpoint_hash' => hash('sha256', self::ENDPOINT), 'p256dh' => self::P256DH, 'auth' => self::AUTH,
            'active' => 1, 'consecutive_failures' => 2, 'created_at' => '2026-12-15 11:00:00', 'updated_at' => '2026-12-15 11:00:00',
        ]);
    }

    private function sender(PushResult $result): ScriptedPushSender
    {
        $sender = new ScriptedPushSender(fn (): PushResult => $result);
        $this->app->instance(PushSender::class, $sender);

        return $sender;
    }

    private function row(int $id): stdClass
    {
        return DB::table('push_subscriptions')->where('id', $id)->first();
    }

    /** @return array{int, string} */
    private function runCommand(string $subscription): array
    {
        $code = Artisan::call('orchid:test-push', ['subscription' => $subscription]);

        return [$code, Artisan::output()];
    }

    public function test_it_sends_one_fixed_notification_without_making_a_window(): void
    {
        $id = $this->subscription();
        $sender = $this->sender(PushResult::sent(201));
        $before = $this->row($id);

        [$code, $output] = $this->runCommand((string) $id);

        $this->assertSame(0, $code);
        $this->assertCount(1, $sender->sent);
        $recipient = $sender->sent[0]['recipient'];
        $this->assertSame([self::ENDPOINT, self::P256DH, self::AUTH], [$recipient->endpoint, $recipient->p256dh, $recipient->auth]);
        $message = $sender->sent[0]['message'];
        $this->assertSame(
            ['v' => 1, 'kind' => 'move_required', 'due_on' => '2026-12-15', 'tag' => 'test-push', 'url' => '/orchids'],
            json_decode($message->payload, true),
        );
        $this->assertSame('test-push', $message->topic);
        $this->assertSame(PushUrgency::Normal, $message->urgency);
        $this->assertSame(300, $message->ttlSeconds(Carbon::now()));
        $this->assertStringContainsString('sent:201', $output);
        $this->assertSame(0, DB::table('push_alert_windows')->count());
        $this->assertSame(0, DB::table('push_deliveries')->count());
        $this->assertEquals($before, $this->row($id));
    }

    public function test_due_on_is_the_jst_date(): void
    {
        Carbon::setTestNow('2026-12-15 16:00:00');
        $id = $this->subscription();
        $sender = $this->sender(PushResult::sent(201));

        $this->runCommand((string) $id);

        $this->assertSame('2026-12-16', json_decode($sender->sent[0]['message']->payload, true)['due_on']);
    }

    /** @return array<string, array{PushResult, string}> */
    public static function notSent(): array
    {
        return [
            'gone' => [PushResult::expired(410), 'expired:410'],
            'temporary' => [PushResult::retry(503), 'retry:503'],
            'rejected' => [PushResult::failed(400), 'failed:400'],
            'not configured' => [PushResult::notConfigured(), 'not_configured'],
        ];
    }

    #[DataProvider('notSent')]
    public function test_a_result_other_than_sent_is_a_failure_and_changes_nothing(PushResult $result, string $shown): void
    {
        $id = $this->subscription();
        $this->sender($result);
        $before = $this->row($id);

        [$code, $output] = $this->runCommand((string) $id);

        $this->assertSame(1, $code);
        $this->assertStringContainsString($shown, $output);
        $this->assertEquals($before, $this->row($id));
        foreach (self::SECRET_PREFIXES as $secret) {
            $this->assertStringNotContainsString($secret, $output);
        }
    }

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function unusable(): array
    {
        return [
            'unknown id' => ['987654', []],
            'not a number' => ['abc', []],
            'negative' => ['-1', []],
            'decimal of an existing id' => ['{id}.0', []],
            'plus sign' => ['+{id}', []],
            'padded' => [' {id}', []],
            'hex' => ['0x{id}', []],
            'inactive' => ['same', ['active' => 0]],
            'deactivated' => ['same', ['deactivated_at' => '2026-12-15 11:00:00', 'deactivation_reason' => 'user']],
        ];
    }

    /** @param array<string, mixed> $state */
    #[DataProvider('unusable')]
    public function test_a_subscription_that_cannot_be_used_is_refused_without_sending(string $argument, array $state): void
    {
        $id = $this->subscription($state);
        $sender = $this->sender(PushResult::sent(201));

        [$code, $output] = $this->runCommand($argument === 'same' ? (string) $id : str_replace('{id}', (string) $id, $argument));

        $this->assertSame(1, $code);
        $this->assertCount(0, $sender->sent);
        foreach (self::SECRET_PREFIXES as $secret) {
            $this->assertStringNotContainsString($secret, $output);
        }
    }

    public function test_the_success_output_has_no_secret(): void
    {
        $id = $this->subscription();
        $this->sender(PushResult::sent(201));

        [, $output] = $this->runCommand((string) $id);

        $this->assertNotSame('', trim($output));
        foreach (self::SECRET_PREFIXES as $secret) {
            $this->assertStringNotContainsString($secret, $output);
        }
        $this->assertStringNotContainsString('move_required', $output);
    }
}
