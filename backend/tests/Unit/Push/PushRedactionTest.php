<?php

namespace Tests\Unit\Push;

use App\Application\Services\Push\PushMessage;
use App\Application\Services\Push\PushRecipient;
use App\Application\Services\Push\PushUrgency;
use App\Infrastructure\Push\WebPushSender;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use LogicException;
use Monolog\Formatter\JsonFormatter;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\StreamHandler;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\RecordingHttpClient;
use Tests\TestCase;

class PushRedactionTest extends TestCase
{
    private const ENDPOINT = 'https://push.example.test/send/SECRET-ENDPOINT-FRAGMENT-123';

    private const P256DH = 'SECRET-P256DH-FRAGMENT-456';

    private const AUTH = 'SECRET-AUTH-FRAGMENT-789';

    private const PAYLOAD = '{"v":1,"kind":"SECRET-PAYLOAD-FRAGMENT-000"}';

    private const PUBLIC_KEY = 'SECRET-VAPID-PUBLIC-KEY-222';

    private const PRIVATE_KEY = 'SECRET-VAPID-PRIVATE-KEY-111';

    private const SUBJECT = 'mailto:secret-subject@example.test';

    /** @var list<string> */
    private const SECRETS = [
        'SECRET-ENDPOINT-FRAGMENT-123', 'push.example.test', 'SECRET-P256DH-FRAGMENT-456', 'SECRET-AUTH-FRAGMENT-789',
        'SECRET-PAYLOAD-FRAGMENT-000', 'SECRET-VAPID-PUBLIC-KEY-222', 'SECRET-VAPID-PRIVATE-KEY-111', 'secret-subject@example.test',
    ];

    private function recipient(): PushRecipient
    {
        return new PushRecipient(self::ENDPOINT, self::P256DH, self::AUTH);
    }

    private function message(): PushMessage
    {
        return new PushMessage(self::PAYLOAD, Carbon::now()->addHour(), PushUrgency::High, 'window-42');
    }

    private function sender(): WebPushSender
    {
        return new WebPushSender(new RecordingHttpClient, self::PUBLIC_KEY, self::PRIVATE_KEY, self::SUBJECT);
    }

    /** 実際の Laravel ロガー（Log::info と同じ経路）に書き、ハンドラが整形した文字列を返す。 */
    private function logged(string $formatter, string $level, array $context): string
    {
        $stream = fopen('php://memory', 'w+');
        Log::build([
            'driver' => 'monolog',
            'handler' => StreamHandler::class,
            'handler_with' => ['stream' => $stream],
            'formatter' => $formatter,
            'level' => 'debug',
        ])->{$level}('push probe', $context);
        rewind($stream);
        $output = (string) stream_get_contents($stream);
        fclose($stream);

        return $output;
    }

    private function assertNoSecret(string $text, string $label): void
    {
        foreach (self::SECRETS as $secret) {
            $this->assertStringNotContainsString($secret, $text, "{$label} leaked {$secret}");
        }
    }

    /** @return array<string, array{class-string, string}> */
    public static function logChannelProvider(): array
    {
        $channels = [];
        foreach ([LineFormatter::class => 'line', JsonFormatter::class => 'json'] as $formatter => $name) {
            foreach (['info', 'warning'] as $level) {
                $channels["{$name} {$level}"] = [$formatter, $level];
            }
        }

        return $channels;
    }

    #[DataProvider('logChannelProvider')]
    public function test_values_never_reach_a_log_line(string $formatter, string $level): void
    {
        $output = $this->logged($formatter, $level, [
            'recipient' => $this->recipient(),
            'message' => $this->message(),
            'sender' => $this->sender(),
            'nested' => ['recipient' => $this->recipient(), 'list' => [$this->message()]],
        ]);

        $this->assertStringContainsString('push probe', $output);
        $this->assertNoSecret($output, "{$formatter} {$level}");
    }

    #[DataProvider('logChannelProvider')]
    public function test_the_probe_sees_a_leak_when_values_are_logged_directly(string $formatter, string $level): void
    {
        $output = $this->logged($formatter, $level, ['endpoint' => self::ENDPOINT]);

        $this->assertStringContainsString('SECRET-ENDPOINT-FRAGMENT-123', $output);
    }

    #[DataProvider('logChannelProvider')]
    public function test_the_probe_sees_a_leak_from_an_object_without_redaction(string $formatter, string $level): void
    {
        $bare = new class(self::ENDPOINT, self::P256DH, self::AUTH)
        {
            public function __construct(public string $endpoint, public string $p256dh, public string $auth) {}
        };

        $output = $this->logged($formatter, $level, ['recipient' => $bare]);

        $this->assertStringContainsString('SECRET-ENDPOINT-FRAGMENT-123', $output);
        $this->assertStringContainsString('SECRET-AUTH-FRAGMENT-789', $output);
    }

    public function test_recipient_json_serialize_returns_only_a_redaction_marker(): void
    {
        $recipient = $this->recipient();

        $this->assertSame(['recipient' => 'redacted'], $recipient->jsonSerialize());
        $this->assertSame('{"recipient":"redacted"}', json_encode($recipient));
        $this->assertSame('{"list":[{"recipient":"redacted"}]}', json_encode(['list' => [$recipient]]));
    }

    public function test_message_json_serialize_returns_only_topic_and_urgency(): void
    {
        $message = $this->message();

        $this->assertSame(['topic' => 'window-42', 'urgency' => 'high'], $message->jsonSerialize());
        $this->assertSame('{"topic":"window-42","urgency":"high"}', json_encode($message));
    }

    public function test_sender_json_serialize_returns_only_a_redaction_marker(): void
    {
        $this->assertSame('{"sender":"redacted"}', json_encode($this->sender()));
    }

    /** @return array<string, array{callable(): object}> */
    public static function objectProvider(): array
    {
        return [
            'recipient' => [fn (): PushRecipient => new PushRecipient(self::ENDPOINT, self::P256DH, self::AUTH)],
            'message' => [fn (): PushMessage => new PushMessage(self::PAYLOAD, Carbon::now()->addHour(), PushUrgency::High, 'window-42')],
            'sender' => [fn (): WebPushSender => new WebPushSender(new RecordingHttpClient, self::PUBLIC_KEY, self::PRIVATE_KEY, self::SUBJECT)],
        ];
    }

    #[DataProvider('objectProvider')]
    public function test_json_serialize_and_debug_dumps_hold_no_values(callable $make): void
    {
        $object = $make();

        $this->assertNoSecret((string) json_encode($object), 'json_encode');
        $this->assertNoSecret((string) json_encode(['wrapped' => [$object]], JSON_PRETTY_PRINT), 'json_encode nested');
        $this->assertNoSecret(print_r($object, true), 'print_r');
        ob_start();
        var_dump($object);
        $this->assertNoSecret((string) ob_get_clean(), 'var_dump');
    }

    #[DataProvider('objectProvider')]
    public function test_serialize_holds_no_values_and_cannot_be_restored(callable $make): void
    {
        $serialized = serialize($make());

        $this->assertNoSecret($serialized, 'serialize');
        $this->expectException(LogicException::class);
        unserialize($serialized);
    }

    public function test_serialize_of_an_unprotected_object_leaks_which_the_probe_detects(): void
    {
        $bare = new UnprotectedEndpointStub(self::ENDPOINT);

        $this->assertStringContainsString('SECRET-ENDPOINT-FRAGMENT-123', serialize($bare));
        $this->assertStringContainsString('SECRET-ENDPOINT-FRAGMENT-123', (string) json_encode($bare));
    }

    public function test_sender_still_sends_after_redaction_is_added(): void
    {
        $http = new RecordingHttpClient;
        $http->queue(new Response(201));
        $keys = \Minishlink\WebPush\VAPID::createVapidKeys();
        $sender = new WebPushSender($http, $keys['publicKey'], $keys['privateKey'], 'mailto:ops@example.test');
        $recipient = new PushRecipient(self::ENDPOINT, \Minishlink\WebPush\VAPID::createVapidKeys()['publicKey'], rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '='));

        $this->assertSame('sent:201', (string) $sender->send($recipient, $this->message()));
        $this->assertSame(self::ENDPOINT, $recipient->endpoint);
        $this->assertSame(self::PAYLOAD, $this->message()->payload);
    }
}

/** serialize できる（無名クラスは不可）、伏せ処理なしの対照用オブジェクト。 */
final class UnprotectedEndpointStub
{
    public function __construct(public string $endpoint) {}
}
