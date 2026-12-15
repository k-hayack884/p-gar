<?php

namespace App\Infrastructure\Push;

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;

final class PushHttpClientFactory
{
    public const TIMEOUT_SECONDS = 10;

    public static function make(?callable $handler = null): Client
    {
        return new Client([
            'handler' => $handler === null ? HandlerStack::create() : HandlerStack::create($handler),
            'timeout' => self::TIMEOUT_SECONDS,
            'connect_timeout' => self::TIMEOUT_SECONDS,
            'allow_redirects' => false,
            'http_errors' => false,
        ]);
    }
}
