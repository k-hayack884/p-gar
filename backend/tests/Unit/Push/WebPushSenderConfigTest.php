<?php

namespace Tests\Unit\Push;

use App\Application\Services\Push\PushMessage;
use App\Application\Services\Push\PushOutcome;
use App\Application\Services\Push\PushRecipient;
use App\Application\Services\Push\PushResult;
use App\Application\Services\Push\PushSender;
use App\Application\Services\Push\PushUrgency;
use App\Infrastructure\Push\WebPushSender;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\VAPID;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\RecordingHttpClient;
use Tests\TestCase;

class WebPushSenderConfigTest extends TestCase
{
    private const ENDPOINT = 'https://push.example.test/send/SECRET-ENDPOINT-FRAGMENT-123';

    /** @var array{publicKey: string, privateKey: string} */
    private array $vapid;

    private PushRecipient $recipient;

    private RecordingHttpClient $http;

    protected function setUp(): void
    {
        parent::setUp();

        $this->vapid = VAPID::createVapidKeys();
        $this->recipient = new PushRecipient(self::ENDPOINT, VAPID::createVapidKeys()['publicKey'], rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '='));
        $this->http = new RecordingHttpClient;
        Carbon::setTestNow('2026-12-15 10:00:00 UTC');
    }

    private function sender(?string $public = 'default', ?string $private = 'default', ?string $subject = 'mailto:ops@example.test'): WebPushSender
    {
        return new WebPushSender(
            $this->http,
            $public === 'default' ? $this->vapid['publicKey'] : $public,
            $private === 'default' ? $this->vapid['privateKey'] : $private,
            $subject,
        );
    }

    private function message(): PushMessage
    {
        return new PushMessage('{"v":1}', Carbon::now()->addHour(), PushUrgency::High, 'window-42');
    }

    /** @return array<string, array{string}> */
    public static function acceptedSubjectProvider(): array
    {
        return [
            'upper mailto' => ['MAILTO:ops@example.test'],
            'mixed mailto' => ['Mailto:ops@example.test'],
            'upper https' => ['HTTPS://example.test/contact'],
            'mixed https' => ['Https://example.test/contact'],
            'lower mailto' => ['mailto:ops@example.test'],
            'lower https' => ['https://example.test/contact'],
        ];
    }

    #[DataProvider('acceptedSubjectProvider')]
    public function test_subject_scheme_is_case_insensitive(string $subject): void
    {
        $this->http->queue(new Response(201));

        $result = $this->sender('default', 'default', $subject)->send($this->recipient, $this->message());

        $this->assertEquals(PushResult::sent(201), $result);
        $this->assertCount(1, $this->http->requests);
    }

    /** @return array<string, array{string}> */
    public static function rejectedSubjectProvider(): array
    {
        return [
            'lower http' => ['http://example.test/contact'],
            'upper http' => ['HTTP://example.test/contact'],
            'mixed http' => ['Http://example.test/contact'],
            'lower mailto without @' => ['mailto:ops'],
            'upper mailto without @' => ['MAILTO:ops'],
            'upper mailto without local part' => ['MAILTO:@example.test'],
            'upper mailto without domain' => ['MAILTO:ops@'],
            'upper mailto with space' => ['MAILTO: ops@example.test'],
            'upper https without host' => ['HTTPS://'],
            'upper https with space' => ['HTTPS:// example.test'],
            'no scheme' => ['ops@example.test'],
            'scheme in the middle' => ['x MAILTO:ops@example.test'],
            'trailing newline' => ["MAILTO:ops@example.test\n"],
        ];
    }

    #[DataProvider('rejectedSubjectProvider')]
    public function test_malformed_subjects_stay_rejected_in_any_case(string $subject): void
    {
        Log::spy();

        $result = $this->sender('default', 'default', $subject)->send($this->recipient, $this->message());

        $this->assertEquals(PushResult::notConfigured(), $result);
        $this->assertCount(0, $this->http->requests);
    }

    /** @return array<string, array{string|null, string|null, string|null, list<string>}> */
    public static function problemProvider(): array
    {
        return [
            'public null' => [null, 'default', 'mailto:ops@example.test', ['public_key_missing']],
            'public blank' => ['  ', 'default', 'mailto:ops@example.test', ['public_key_missing']],
            'private null' => ['default', null, 'mailto:ops@example.test', ['private_key_missing']],
            'private blank' => ['default', '', 'mailto:ops@example.test', ['private_key_missing']],
            'subject null' => ['default', 'default', null, ['subject_missing']],
            'subject blank' => ['default', 'default', ' ', ['subject_missing']],
            'all missing' => [null, null, null, ['public_key_missing', 'private_key_missing', 'subject_missing']],
            'subject malformed' => ['default', 'default', 'http://example.test/contact', ['subject_format']],
            'subject malformed and key missing' => [null, 'default', 'not a subject', ['public_key_missing', 'subject_format']],
            'keys invalid' => ['not-a-key', 'not-a-key', 'mailto:ops@example.test', ['vapid_keys_invalid']],
        ];
    }

    /** @param list<string> $reasons */
    #[DataProvider('problemProvider')]
    public function test_not_configured_is_warned_once_with_field_names_only(?string $public, ?string $private, ?string $subject, array $reasons): void
    {
        Log::spy();
        $sender = $this->sender($public, $private, $subject);

        $results = [
            $sender->send($this->recipient, $this->message()),
            $sender->send($this->recipient, $this->message()),
            $sender->send($this->recipient, $this->message()),
        ];

        foreach ($results as $result) {
            $this->assertEquals(PushResult::notConfigured(), $result);
        }
        $this->assertCount(0, $this->http->requests);
        Log::shouldHaveReceived('warning')->once();
        Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context) use ($reasons): bool {
            $this->assertSame('Web Push is not configured; notifications are not sent.', $message);
            $this->assertSame(['reasons' => $reasons], $context);

            return true;
        })->once();
        foreach (['emergency', 'alert', 'critical', 'error', 'notice', 'info', 'debug', 'log', 'write'] as $level) {
            Log::shouldNotHaveReceived($level);
        }
    }

    public function test_warning_text_holds_no_configured_value(): void
    {
        Log::spy();
        $secretSubject = 'http://SECRET-SUBJECT-FRAGMENT.example.test/contact';

        $this->sender('SECRET-PUBLIC-KEY-FRAGMENT', 'SECRET-PRIVATE-KEY-FRAGMENT', $secretSubject)->send($this->recipient, $this->message());

        Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context): bool {
            $text = $message.json_encode($context);
            foreach (['SECRET-SUBJECT-FRAGMENT', 'SECRET-PUBLIC-KEY-FRAGMENT', 'SECRET-PRIVATE-KEY-FRAGMENT', 'SECRET-ENDPOINT-FRAGMENT-123', 'push.example.test', 'example.test'] as $secret) {
                $this->assertStringNotContainsString($secret, $text);
            }

            return true;
        })->once();
    }

    public function test_each_sender_instance_warns_for_its_own_first_attempt(): void
    {
        Log::spy();

        $this->sender(null)->send($this->recipient, $this->message());
        $this->sender(null)->send($this->recipient, $this->message());

        Log::shouldHaveReceived('warning')->twice();
    }

    public function test_configured_sender_never_warns(): void
    {
        Log::spy();
        $this->http->queue(new Response(201), new Response(410), new Response(500));

        foreach (range(1, 3) as $ignored) {
            $this->sender()->send($this->recipient, $this->message());
        }
        $this->sender()->send(new PushRecipient('', '', ''), $this->message());

        Log::shouldNotHaveReceived('warning');
    }

    public function test_unconfigured_attempt_is_the_only_trigger_not_a_blank_recipient(): void
    {
        Log::spy();

        $this->sender(null)->send(new PushRecipient('', '', ''), $this->message());

        Log::shouldHaveReceived('warning')->once();
    }

    public function test_provider_shares_one_sender_so_the_warning_is_once_per_process(): void
    {
        Log::spy();
        config(['services.web_push.public_key' => null, 'services.web_push.private_key' => null, 'services.web_push.subject' => null]);
        $this->app->forgetInstance(PushSender::class);

        $first = app(PushSender::class);
        $second = app(PushSender::class);
        $first->send($this->recipient, $this->message());
        $second->send($this->recipient, $this->message());
        app(PushSender::class)->send($this->recipient, $this->message());

        $this->assertInstanceOf(WebPushSender::class, $first);
        $this->assertSame($first, $second);
        $this->assertSame(PushOutcome::NotConfigured, $first->send($this->recipient, $this->message())->outcome);
        Log::shouldHaveReceived('warning')->once();
    }
}
