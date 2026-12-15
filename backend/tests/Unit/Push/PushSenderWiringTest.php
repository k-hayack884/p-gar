<?php

namespace Tests\Unit\Push;

use App\Application\Services\Push\PushMessage;
use App\Application\Services\Push\PushOutcome;
use App\Application\Services\Push\PushRecipient;
use App\Application\Services\Push\PushResult;
use App\Application\Services\Push\PushSender;
use App\Application\Services\Push\PushUrgency;
use App\Infrastructure\Push\PushHttpClientFactory;
use App\Infrastructure\Push\WebPushSender;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Minishlink\WebPush\VAPID;
use Psr\Http\Message\RequestInterface;
use ReflectionProperty;
use Tests\Support\FakePushSender;
use Tests\TestCase;

class PushSenderWiringTest extends TestCase
{
    private function recipient(): PushRecipient
    {
        return new PushRecipient('https://push.example.test/send/abc', VAPID::createVapidKeys()['publicKey'], rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '='));
    }

    private function message(): PushMessage
    {
        return new PushMessage('{"v":1}', Carbon::now()->addHour(), PushUrgency::High, 'window-1');
    }

    private function sender(MockHandler $handler): WebPushSender
    {
        $keys = VAPID::createVapidKeys();

        return new WebPushSender(PushHttpClientFactory::make($handler), $keys['publicKey'], $keys['privateKey'], 'mailto:ops@example.test');
    }

    public function test_tests_get_a_fake_sender_by_default(): void
    {
        $this->assertInstanceOf(FakePushSender::class, app(PushSender::class));
        $this->assertSame($this->pushSender, app(PushSender::class));

        $result = app(PushSender::class)->send($this->recipient(), $this->message());

        $this->assertEquals(PushResult::sent(201), $result);
        $this->assertCount(1, $this->pushSender->sent);

        $this->pushSender->queue(PushResult::expired(410), PushResult::retry(503, 30));
        $this->assertSame(PushOutcome::Expired, app(PushSender::class)->send($this->recipient(), $this->message())->outcome);
        $this->assertSame(30, app(PushSender::class)->send($this->recipient(), $this->message())->retryAfterSeconds);
        $this->assertEquals(PushResult::sent(201), app(PushSender::class)->send($this->recipient(), $this->message()));
    }

    public function test_provider_binds_the_web_push_sender_from_config(): void
    {
        config(['services.web_push.public_key' => 'configured-public', 'services.web_push.private_key' => 'configured-private', 'services.web_push.subject' => 'mailto:configured@example.test']);
        $this->app->forgetInstance(PushSender::class);

        $sender = app(PushSender::class);

        $this->assertInstanceOf(WebPushSender::class, $sender);
        foreach (['publicKey' => 'configured-public', 'privateKey' => 'configured-private', 'subject' => 'mailto:configured@example.test'] as $property => $value) {
            $this->assertSame($value, (new ReflectionProperty(WebPushSender::class, $property))->getValue($sender));
        }
    }

    public function test_real_binding_without_keys_does_not_send(): void
    {
        config(['services.web_push.public_key' => null, 'services.web_push.private_key' => null, 'services.web_push.subject' => null]);
        $this->app->forgetInstance(PushSender::class);

        $this->assertEquals(PushResult::notConfigured(), app(PushSender::class)->send($this->recipient(), $this->message()));
    }

    public function test_http_client_uses_10_second_timeouts_without_redirects_or_http_errors(): void
    {
        $seen = [];
        $handler = new MockHandler([function (RequestInterface $request, array $options) use (&$seen) {
            $seen = $options;

            return new Response(201);
        }]);

        $this->assertSame(PushOutcome::Sent, $this->sender($handler)->send($this->recipient(), $this->message())->outcome);

        $this->assertSame(10, PushHttpClientFactory::TIMEOUT_SECONDS);
        $this->assertSame(10, $seen['timeout']);
        $this->assertSame(10, $seen['connect_timeout']);
        $this->assertFalse($seen['allow_redirects']);
        $this->assertFalse($seen['http_errors']);
    }

    public function test_redirect_is_not_followed_and_error_status_is_classified(): void
    {
        $handler = new MockHandler([
            new Response(302, ['Location' => 'https://elsewhere.example.test/']),
            new Response(410),
            new Response(500, ['Retry-After' => '45']),
        ]);
        $sender = $this->sender($handler);

        $this->assertEquals(PushResult::failed(302), $sender->send($this->recipient(), $this->message()));
        $this->assertEquals(PushResult::expired(410), $sender->send($this->recipient(), $this->message()));
        $this->assertEquals(PushResult::retry(500, 45), $sender->send($this->recipient(), $this->message()));
        $this->assertCount(0, $handler);
    }
}
