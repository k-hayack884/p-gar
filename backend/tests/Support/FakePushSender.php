<?php

namespace Tests\Support;

use App\Application\Services\Push\PushMessage;
use App\Application\Services\Push\PushRecipient;
use App\Application\Services\Push\PushResult;
use App\Application\Services\Push\PushSender;

final class FakePushSender implements PushSender
{
    /** @var list<array{recipient: PushRecipient, message: PushMessage}> */
    public array $sent = [];

    /** @var list<PushResult> */
    private array $queue = [];

    public function queue(PushResult ...$results): self
    {
        array_push($this->queue, ...$results);

        return $this;
    }

    public function send(PushRecipient $recipient, PushMessage $message): PushResult
    {
        $this->sent[] = ['recipient' => $recipient, 'message' => $message];

        return array_shift($this->queue) ?? PushResult::sent(201);
    }
}
