<?php

namespace Tests\Unit\Push;

use App\Application\Services\Push\PushMessage;
use App\Application\Services\Push\PushOutcome;
use App\Application\Services\Push\PushRecipient;
use App\Application\Services\Push\PushResult;
use App\Application\Services\Push\PushUrgency;
use App\Infrastructure\Push\WebPushSender;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\VAPID;
use Mockery\Exception\InvalidCountException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\RecordingHttpClient;
use Tests\TestCase;

class WebPushSenderTest extends TestCase
{
    private const ENDPOINT = 'https://push.example.test/send/SECRET-ENDPOINT-FRAGMENT-123';

    private const SUBJECT = 'mailto:ops@example.test';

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

    private function sender(?string $public = 'default', ?string $private = 'default', ?string $subject = 'default'): WebPushSender
    {
        return new WebPushSender(
            $this->http,
            $public === 'default' ? $this->vapid['publicKey'] : $public,
            $private === 'default' ? $this->vapid['privateKey'] : $private,
            $subject === 'default' ? self::SUBJECT : $subject,
        );
    }

    private function message(int $ttl = 3600, string $topic = 'window-42', PushUrgency $urgency = PushUrgency::High, string $payload = '{"v":1,"kind":"move_required","due_on":"2026-12-16","tag":"window:42","url":"/orchid/alerts"}'): PushMessage
    {
        return new PushMessage($payload, Carbon::now()->addSeconds($ttl), $urgency, $topic);
    }

    /** @return array<string, array{int, PushOutcome, int|null}> */
    public static function statusProvider(): array
    {
        return [
            '201' => [201, PushOutcome::Sent, 201],
            '200' => [200, PushOutcome::Sent, 200],
            '202' => [202, PushOutcome::Sent, 202],
            '299' => [299, PushOutcome::Sent, 299],
            '300' => [300, PushOutcome::Failed, 300],
            '199' => [199, PushOutcome::Failed, 199],
            '499' => [499, PushOutcome::Failed, 499],
            '500 boundary' => [500, PushOutcome::Retry, 500],
            '404' => [404, PushOutcome::Expired, 404],
            '410' => [410, PushOutcome::Expired, 410],
            '429' => [429, PushOutcome::Retry, 429],
            '500' => [500, PushOutcome::Retry, 500],
            '503' => [503, PushOutcome::Retry, 503],
            '599' => [599, PushOutcome::Retry, 599],
            '401' => [401, PushOutcome::AuthError, 401],
            '403' => [403, PushOutcome::AuthError, 403],
            '400' => [400, PushOutcome::Failed, 400],
            '413' => [413, PushOutcome::Failed, 413],
            '422' => [422, PushOutcome::Failed, 422],
            '408' => [408, PushOutcome::Failed, 408],
            '302' => [302, PushOutcome::Failed, 302],
        ];
    }

    #[DataProvider('statusProvider')]
    public function test_response_status_is_classified(int $status, PushOutcome $outcome, ?int $reported): void
    {
        $this->http->queue(new Response($status));

        $result = $this->sender()->send($this->recipient, $this->message());

        $this->assertSame($outcome, $result->outcome);
        $this->assertSame($reported, $result->statusCode);
        $this->assertNull($result->retryAfterSeconds);
        $this->assertCount(1, $this->http->requests);
    }

    public function test_missing_response_is_retry_without_status(): void
    {
        $request = new Request('POST', self::ENDPOINT);
        $this->http->queue(new ConnectException('cURL error 28 for '.self::ENDPOINT, $request));

        $result = $this->sender()->send($this->recipient, $this->message());

        $this->assertEquals(PushResult::retry(), $result);
        $this->assertNull($result->statusCode);
    }

    public function test_unexpected_transport_exception_is_retry(): void
    {
        $this->http->queue(new RuntimeException('boom '.self::ENDPOINT));

        $this->assertEquals(PushResult::retry(), $this->sender()->send($this->recipient, $this->message()));
        $this->assertCount(1, $this->http->requests);
    }

    /** @return array<string, array{string|null, int|null}> */
    public static function retryAfterProvider(): array
    {
        return [
            'seconds' => ['120', 120],
            'zero' => ['0', 0],
            'padded' => [' 30 ', 30],
            'http date' => ['Tue, 15 Dec 2026 10:05:00 GMT', 300],
            'date in the past' => ['Tue, 15 Dec 2026 09:00:00 GMT', 0],
            'garbage' => ['soon', null],
            'negative' => ['-5', null],
            'overlong digits' => ['99999999999', null],
            'empty' => ['', null],
            'absent' => [null, null],
        ];
    }

    #[DataProvider('retryAfterProvider')]
    public function test_retry_after_is_kept_for_429_and_5xx(?string $header, ?int $seconds): void
    {
        $previous = date_default_timezone_get();
        date_default_timezone_set('Asia/Tokyo');
        try {
            foreach ([429, 503] as $status) {
                $this->http->queue(new Response($status, $header === null ? [] : ['Retry-After' => $header]));
                $result = $this->sender()->send($this->recipient, $this->message());
                $this->assertEquals(PushResult::retry($status, $seconds), $result, "status {$status}");
            }
        } finally {
            date_default_timezone_set($previous);
        }
    }

    public function test_retry_after_is_trimmed_even_when_the_psr7_implementation_does_not_trim(): void
    {
        $this->http->queue(new class(429) extends Response
        {
            public function getHeaderLine($header): string
            {
                return $header === 'Retry-After' ? " 30 \t" : parent::getHeaderLine($header);
            }
        });

        $this->assertEquals(PushResult::retry(429, 30), $this->sender()->send($this->recipient, $this->message()));
    }

    public function test_retry_after_is_not_kept_for_other_statuses(): void
    {
        foreach ([201, 400, 401, 404, 410] as $status) {
            $this->http->queue(new Response($status, ['Retry-After' => '60']));
            $this->assertNull($this->sender()->send($this->recipient, $this->message())->retryAfterSeconds, "status {$status}");
        }
    }

    public function test_request_headers_and_encrypted_body(): void
    {
        $payload = '{"v":1,"kind":"move_required","due_on":"2026-12-16","tag":"window:42","url":"/orchid/alerts"}';

        $this->sender()->send($this->recipient, $this->message(5400, 'window-42', PushUrgency::High, $payload));

        $this->assertCount(1, $this->http->requests);
        $request = $this->http->requests[0];
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame(self::ENDPOINT, (string) $request->getUri());
        $this->assertSame('aes128gcm', $request->getHeaderLine('Content-Encoding'));
        $this->assertSame('5400', $request->getHeaderLine('TTL'));
        $this->assertSame('high', $request->getHeaderLine('Urgency'));
        $this->assertSame('window-42', $request->getHeaderLine('Topic'));
        $this->assertSame('application/octet-stream', $request->getHeaderLine('Content-Type'));
        $this->assertFalse($request->hasHeader('Crypto-Key'));
        $this->assertFalse($request->hasHeader('Encryption'));

        $body = (string) $request->getBody();
        $this->assertSame((string) strlen($body), $request->getHeaderLine('Content-Length'));
        $this->assertGreaterThan(strlen($payload), strlen($body));
        $this->assertStringNotContainsString('move_required', $body);

        $this->assertSame(1, preg_match('/\Avapid t=([\w-]+)\.([\w-]+)\.([\w-]+), k=([\w-]+)\z/', $request->getHeaderLine('Authorization'), $match));
        $claims = json_decode(base64_decode(strtr($match[2], '-_', '+/')), true);
        $this->assertSame('https://push.example.test', $claims['aud']);
        $this->assertSame(self::SUBJECT, $claims['sub']);
        $this->assertSame($this->vapid['publicKey'], $match[4]);
    }

    /** @return array<string, array{PushUrgency, string}> */
    public static function urgencyProvider(): array
    {
        return [
            'very-low' => [PushUrgency::VeryLow, 'very-low'],
            'low' => [PushUrgency::Low, 'low'],
            'normal' => [PushUrgency::Normal, 'normal'],
            'high' => [PushUrgency::High, 'high'],
        ];
    }

    #[DataProvider('urgencyProvider')]
    public function test_urgency_header(PushUrgency $urgency, string $header): void
    {
        $this->sender()->send($this->recipient, $this->message(3600, 'window-42', $urgency));

        $this->assertSame($header, $this->http->requests[0]->getHeaderLine('Urgency'));
    }

    /** @return array<string, array{int, string}> */
    public static function ttlProvider(): array
    {
        return [
            'already ended' => [-100, '60'],
            'zero' => [0, '60'],
            'below floor' => [59, '60'],
            'floor' => [60, '60'],
            'just above floor' => [61, '61'],
            'middle' => [7200, '7200'],
            'ceiling minus one' => [43199, '43199'],
            'ceiling' => [43200, '43200'],
            'above ceiling' => [43201, '43200'],
            'days away' => [259200, '43200'],
        ];
    }

    #[DataProvider('ttlProvider')]
    public function test_ttl_is_seconds_until_window_end_within_bounds(int $seconds, string $ttl): void
    {
        $this->sender()->send($this->recipient, $this->message($seconds));

        $this->assertSame($ttl, $this->http->requests[0]->getHeaderLine('TTL'));
    }

    /** @return array<string, array{string|null, string|null, string|null}> */
    public static function missingConfigProvider(): array
    {
        return [
            'public null' => [null, 'default', 'default'],
            'public blank' => ['  ', 'default', 'default'],
            'private null' => ['default', null, 'default'],
            'private blank' => ['default', '', 'default'],
            'subject null' => ['default', 'default', null],
            'subject blank' => ['default', 'default', ' '],
            'all missing' => [null, null, null],
            'invalid keys' => ['not-a-key', 'not-a-key', 'default'],
            'invalid subject' => ['default', 'default', 'not a subject'],
            'subject without scheme' => ['default', 'default', 'ops@example.test'],
            'subject http' => ['default', 'default', 'http://example.test/contact'],
            'subject mailto without address' => ['default', 'default', 'mailto:ops'],
        ];
    }

    #[DataProvider('missingConfigProvider')]
    public function test_unconfigured_keys_return_not_configured_without_sending(?string $public, ?string $private, ?string $subject): void
    {
        $result = $this->sender($public, $private, $subject)->send($this->recipient, $this->message());

        $this->assertEquals(PushResult::notConfigured(), $result);
        $this->assertCount(0, $this->http->requests);
    }

    public function test_https_url_subject_is_accepted(): void
    {
        $this->assertSame(PushOutcome::Sent, $this->sender('default', 'default', 'https://example.test/contact')->send($this->recipient, $this->message())->outcome);
    }

    public function test_preparation_failures_are_failed_without_sending(): void
    {
        $badKey = new PushRecipient(self::ENDPOINT, 'not-a-public-key', $this->recipient->auth);
        $badAuth = new PushRecipient(self::ENDPOINT, $this->recipient->p256dh, 'x');
        $tooLong = $this->message(3600, 'window-42', PushUrgency::High, str_repeat('a', 5000));

        $this->assertEquals(PushResult::failed(), $this->sender()->send($badKey, $this->message()));
        $this->assertEquals(PushResult::failed(), $this->sender()->send($badAuth, $this->message()));
        $this->assertEquals(PushResult::failed(), $this->sender()->send($this->recipient, $tooLong));
        $this->assertCount(0, $this->http->requests);
    }

    public function test_blank_recipient_fields_are_failed_without_sending(): void
    {
        foreach ([
            new PushRecipient('', $this->recipient->p256dh, $this->recipient->auth),
            new PushRecipient(self::ENDPOINT, '', $this->recipient->auth),
            new PushRecipient(self::ENDPOINT, $this->recipient->p256dh, ' '),
        ] as $recipient) {
            $this->assertEquals(PushResult::failed(), $this->sender()->send($recipient, $this->message()));
        }
        $this->assertCount(0, $this->http->requests);
    }

    public function test_endpoint_fragments_never_reach_logs_or_result_representations(): void
    {
        Log::spy();
        $request = new Request('POST', self::ENDPOINT);
        $this->http->queue(
            new Response(201), new Response(404), new Response(410), new Response(429), new Response(500),
            new Response(400), new Response(401), new Response(302),
            new ConnectException('failed '.self::ENDPOINT, $request), new RuntimeException('boom '.self::ENDPOINT),
        );
        $results = [];
        for ($i = 0; $i < 10; $i++) {
            $results[] = $this->sender()->send($this->recipient, $this->message());
        }
        $results[] = $this->sender(null)->send($this->recipient, $this->message());
        $results[] = $this->sender()->send(new PushRecipient(self::ENDPOINT, 'bad', 'bad'), $this->message());

        foreach (['emergency', 'alert', 'critical', 'error', 'notice', 'info', 'debug', 'log', 'write'] as $level) {
            Log::shouldNotHaveReceived($level);
        }
        // 未設定の送信1回だけが、固定文とフィールド名だけの warning を1件残す。
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => $context === ['reasons' => ['public_key_missing']])->once();
        Log::shouldHaveReceived('warning')->once();

        $secrets = ['SECRET-ENDPOINT-FRAGMENT-123', 'push.example.test', $this->recipient->p256dh, $this->recipient->auth, $this->vapid['privateKey'], 'move_required'];
        foreach ($results as $result) {
            $representations = [(string) $result, json_encode($result), var_export($result, true), print_r($result, true), serialize($result)];
            foreach ($representations as $text) {
                foreach ($secrets as $secret) {
                    $this->assertStringNotContainsString($secret, $text);
                }
            }
        }
        $debug = print_r($this->recipient, true).print_r($this->message(), true);
        foreach (['SECRET-ENDPOINT-FRAGMENT-123', $this->recipient->p256dh, $this->recipient->auth, 'move_required'] as $secret) {
            $this->assertStringNotContainsString($secret, $debug);
        }
    }

    public function test_log_spy_detects_a_leak_when_one_is_logged(): void
    {
        Log::spy();
        Log::warning('leak '.self::ENDPOINT);

        Log::shouldHaveReceived('warning');
        $this->expectException(InvalidCountException::class);
        Log::shouldNotHaveReceived('warning');
    }

    public function test_result_string_and_json(): void
    {
        $this->assertSame('sent:201', (string) PushResult::sent(201));
        $this->assertSame('not_configured', (string) PushResult::notConfigured());
        $this->assertSame(['outcome' => 'retry', 'status_code' => 429, 'retry_after_seconds' => 30], PushResult::retry(429, 30)->jsonSerialize());
    }
}
