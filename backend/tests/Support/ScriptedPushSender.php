<?php

namespace Tests\Support;

use App\Application\Services\Push\PushMessage;
use App\Application\Services\Push\PushRecipient;
use App\Application\Services\Push\PushResult;
use App\Application\Services\Push\PushSender;
use Closure;

/** 送信ごとに呼び出す関数で結果を決めるフェイク。送信中の状態変化や例外を再現する。 */
final class ScriptedPushSender implements PushSender
{
    /** @var list<array{recipient: PushRecipient, message: PushMessage}> */
    public array $sent = [];

    /** @param Closure(PushRecipient, PushMessage, int): PushResult $script */
    public function __construct(private readonly Closure $script) {}

    public function send(PushRecipient $recipient, PushMessage $message): PushResult
    {
        $this->sent[] = ['recipient' => $recipient, 'message' => $message];

        return ($this->script)($recipient, $message, count($this->sent));
    }
}
