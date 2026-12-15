<?php

namespace App\Application\UseCases\Orchid;

use App\Domain\ValueObjects\UserId;
use Carbon\CarbonImmutable;

if (! class_exists(AlertEvaluator::class)) {
    class AlertEvaluator
    {
        public function windowsFor(UserId $user, CarbonImmutable $now): array
        {
            throw new \LogicException('Expected a mock evaluator');
        }
    }
}

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

if (! class_exists(SendPushNotification::class)) {
    class SendPushNotification implements ShouldQueue
    {
        use Queueable;

        public function __construct(public int $deliveryId) {}
    }
}
