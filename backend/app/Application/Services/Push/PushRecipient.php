<?php

namespace App\Application\Services\Push;

use JsonSerializable;
use LogicException;

final readonly class PushRecipient implements JsonSerializable
{
    public function __construct(
        public string $endpoint,
        public string $p256dh,
        public string $auth,
    ) {}

    /**
     * Monolog・json_encode が使う。endpoint・鍵は出さない。
     *
     * @return array<string, string>
     */
    public function jsonSerialize(): array
    {
        return ['recipient' => 'redacted'];
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['recipient' => 'redacted'];
    }

    /** @return array<string, string> */
    public function __serialize(): array
    {
        return ['recipient' => 'redacted'];
    }

    /** @param array<string, mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new LogicException('A push recipient cannot be restored from serialized data.');
    }
}
