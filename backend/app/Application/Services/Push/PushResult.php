<?php

namespace App\Application\Services\Push;

use JsonSerializable;
use Stringable;

/** 送信結果。endpoint・鍵・payload・送信先の理由文は持たない。 */
final readonly class PushResult implements JsonSerializable, Stringable
{
    private function __construct(
        public PushOutcome $outcome,
        public ?int $statusCode = null,
        public ?int $retryAfterSeconds = null,
    ) {}

    public static function sent(int $statusCode): self
    {
        return new self(PushOutcome::Sent, $statusCode);
    }

    public static function expired(int $statusCode): self
    {
        return new self(PushOutcome::Expired, $statusCode);
    }

    public static function retry(?int $statusCode = null, ?int $retryAfterSeconds = null): self
    {
        return new self(PushOutcome::Retry, $statusCode, $retryAfterSeconds);
    }

    public static function failed(?int $statusCode = null): self
    {
        return new self(PushOutcome::Failed, $statusCode);
    }

    public static function authError(int $statusCode): self
    {
        return new self(PushOutcome::AuthError, $statusCode);
    }

    public static function notConfigured(): self
    {
        return new self(PushOutcome::NotConfigured);
    }

    /** @return array{outcome: string, status_code: int|null, retry_after_seconds: int|null} */
    public function jsonSerialize(): array
    {
        return [
            'outcome' => $this->outcome->value,
            'status_code' => $this->statusCode,
            'retry_after_seconds' => $this->retryAfterSeconds,
        ];
    }

    public function __toString(): string
    {
        return $this->outcome->value.($this->statusCode === null ? '' : ':'.$this->statusCode);
    }
}
