<?php

namespace App\Application\Services\Push;

interface PushSender
{
    /** 再送が要る場合も例外にせず、結果の分類で返す。 */
    public function send(PushRecipient $recipient, PushMessage $message): PushResult;
}
