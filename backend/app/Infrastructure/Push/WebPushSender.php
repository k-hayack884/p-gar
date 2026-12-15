<?php

namespace App\Infrastructure\Push;

use App\Application\Services\Push\PushMessage;
use App\Application\Services\Push\PushRecipient;
use App\Application\Services\Push\PushResult;
use App\Application\Services\Push\PushSender;
use DateTimeImmutable;
use DateTimeZone;
use GuzzleHttp\Psr7\HttpFactory;
use Illuminate\Support\Carbon;
use Minishlink\WebPush\ContentEncoding;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * MessageSentReport の getReason()・getEndpoint()・jsonSerialize() は endpoint を含みうるため使わない。
 * 分類は応答の状態コードだけで行い、例外の文面も結果に載せない。
 */
final class WebPushSender implements PushSender
{
    public function __construct(
        private readonly ClientInterface $http,
        private readonly ?string $publicKey,
        private readonly ?string $privateKey,
        private readonly ?string $subject,
    ) {}

    public function send(PushRecipient $recipient, PushMessage $message): PushResult
    {
        $probe = new class($this->http) implements ClientInterface
        {
            public bool $called = false;

            public function __construct(private readonly ClientInterface $inner) {}

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->called = true;

                return $this->inner->sendRequest($request);
            }
        };

        $webPush = $this->webPush($probe);
        if ($webPush === null) {
            return PushResult::notConfigured();
        }
        if (trim($recipient->endpoint) === '' || trim($recipient->p256dh) === '' || trim($recipient->auth) === '') {
            return PushResult::failed();
        }

        try {
            $report = $webPush->sendOneNotification(
                new Subscription($recipient->endpoint, $recipient->p256dh, $recipient->auth, ContentEncoding::aes128gcm),
                $message->payload,
                ['TTL' => $message->ttlSeconds(Carbon::now()), 'urgency' => $message->urgency->value, 'topic' => $message->topic],
            );
        } catch (Throwable) {
            return $probe->called ? PushResult::retry() : PushResult::failed();
        }

        $response = $report->getResponse();

        return $response === null ? PushResult::retry() : $this->classify($response);
    }

    private function webPush(ClientInterface $client): ?WebPush
    {
        foreach ([$this->publicKey, $this->privateKey, $this->subject] as $value) {
            if (! is_string($value) || trim($value) === '') {
                return null;
            }
        }

        if (! preg_match('/\A(mailto:[^\s@]+@[^\s@]+|https:\/\/\S+)\z/', $this->subject)) {
            return null;
        }

        try {
            $factory = new HttpFactory;

            return new WebPush(
                ['VAPID' => ['subject' => $this->subject, 'publicKey' => $this->publicKey, 'privateKey' => $this->privateKey]],
                [],
                $client,
                $factory,
                $factory,
            );
        } catch (Throwable) {
            return null;
        }
    }

    private function classify(ResponseInterface $response): PushResult
    {
        $status = $response->getStatusCode();

        return match (true) {
            $status >= 200 && $status < 300 => PushResult::sent($status),
            $status === 404, $status === 410 => PushResult::expired($status),
            $status === 429, $status >= 500 && $status < 600 => PushResult::retry($status, $this->retryAfter($response)),
            $status === 401, $status === 403 => PushResult::authError($status),
            default => PushResult::failed($status),
        };
    }

    private function retryAfter(ResponseInterface $response): ?int
    {
        $value = trim($response->getHeaderLine('Retry-After'));
        if ($value === '') {
            return null;
        }
        if (ctype_digit($value)) {
            return strlen($value) <= 9 ? (int) $value : null;
        }

        $date = DateTimeImmutable::createFromFormat(DATE_RFC7231, $value, new DateTimeZone('UTC'));

        return $date === false ? null : max(0, $date->getTimestamp() - Carbon::now()->getTimestamp());
    }
}
