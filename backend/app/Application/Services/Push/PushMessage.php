<?php

namespace App\Application\Services\Push;

use DateTimeInterface;
use InvalidArgumentException;

final readonly class PushMessage
{
    public const MIN_TTL_SECONDS = 60;

    public const MAX_TTL_SECONDS = 43200;

    public function __construct(
        public string $payload,
        public DateTimeInterface $windowEnd,
        public PushUrgency $urgency,
        public string $topic,
    ) {
        if ($payload === '') {
            throw new InvalidArgumentException('The push payload must not be empty.');
        }
        if (! preg_match('/\A[A-Za-z0-9_-]{1,32}\z/', $topic)) {
            throw new InvalidArgumentException('The push topic must be 1 to 32 URL-safe characters.');
        }
    }

    /** 窓の終了までの秒数。下限60秒、上限12時間。 */
    public function ttlSeconds(DateTimeInterface $now): int
    {
        $remaining = $this->windowEnd->getTimestamp() - $now->getTimestamp();

        return max(self::MIN_TTL_SECONDS, min(self::MAX_TTL_SECONDS, $remaining));
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['topic' => $this->topic, 'urgency' => $this->urgency->value];
    }
}
