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
use Illuminate\Support\Facades\Log;
use JsonSerializable;
use LogicException;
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
final class WebPushSender implements JsonSerializable, PushSender
{
    private const SUBJECT_PATTERN = '/\A(mailto:[^\s@]+@[^\s@]+|https:\/\/\S+)\z/i';

    private bool $notConfiguredReported = false;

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

        $problems = $this->configurationProblems();
        $webPush = $problems === [] ? $this->webPush($probe) : null;
        if ($webPush === null) {
            $this->reportNotConfigured($problems === [] ? ['vapid_keys_invalid'] : $problems);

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

    /**
     * 未設定・不正な項目の名前だけを返す。値は返さない。
     *
     * @return list<string>
     */
    private function configurationProblems(): array
    {
        $problems = [];
        foreach (['public_key' => $this->publicKey, 'private_key' => $this->privateKey, 'subject' => $this->subject] as $name => $value) {
            if (! is_string($value) || trim($value) === '') {
                $problems[] = $name.'_missing';
            }
        }
        if (! in_array('subject_missing', $problems, true) && ! preg_match(self::SUBJECT_PATTERN, (string) $this->subject)) {
            $problems[] = 'subject_format';
        }

        return $problems;
    }

    /**
     * 同じ送信側からの warning は最初の1回だけ。固定文と項目名だけを書く。
     *
     * @param  list<string>  $reasons
     */
    private function reportNotConfigured(array $reasons): void
    {
        if ($this->notConfiguredReported) {
            return;
        }
        $this->notConfiguredReported = true;

        Log::warning('Web Push is not configured; notifications are not sent.', ['reasons' => $reasons]);
    }

    private function webPush(ClientInterface $client): ?WebPush
    {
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

    /**
     * Monolog・json_encode が使う。鍵・連絡先は出さない。
     *
     * @return array<string, string>
     */
    public function jsonSerialize(): array
    {
        return ['sender' => 'redacted'];
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return $this->jsonSerialize();
    }

    /** @return array<string, string> */
    public function __serialize(): array
    {
        return $this->jsonSerialize();
    }

    /** @param array<string, mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new LogicException('A push sender cannot be restored from serialized data.');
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
