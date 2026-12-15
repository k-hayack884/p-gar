<?php

namespace App\Application\Services\Push;

final readonly class PushRecipient
{
    public function __construct(
        public string $endpoint,
        public string $p256dh,
        public string $auth,
    ) {}

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['recipient' => 'redacted'];
    }
}
