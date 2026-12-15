<?php

namespace Tests;

use App\Application\Services\Push\PushSender;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Support\FakePushSender;

abstract class TestCase extends BaseTestCase
{
    protected FakePushSender $pushSender;

    protected function setUp(): void
    {
        parent::setUp();

        $this->pushSender = new FakePushSender;
        $this->app->instance(PushSender::class, $this->pushSender);
    }
}
