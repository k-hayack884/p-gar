<?php

namespace App\Console\Commands;

use App\Application\UseCases\Orchid\AlertEvaluator;
use App\Application\UseCases\Orchid\DispatchAlertWindow;
use App\Domain\ValueObjects\UserId;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

final class DispatchPushAlertsCommand extends Command
{
    protected $signature = 'orchid:dispatch-push-alerts';

    protected $description = 'Evaluate current orchid risks and queue due notifications';

    public function handle(DispatchAlertWindow $dispatch): int
    {
        $evaluator = app(AlertEvaluator::class);
        $now = CarbonImmutable::now('Asia/Tokyo');
        $failed = false;
        foreach (DB::table('users')->select('id')->lazyById() as $row) {
            try {
                $user = new UserId($row->id);
                // A stored pending window alone is not fresh evidence of danger.
                foreach ($evaluator->windowsFor($user, $now)['windows'] as $window) {
                    if ($window['level'] === 'danger') {
                        $dispatch->execute($user, $window, $now);
                    }
                }
            } catch (Throwable $exception) {
                report($exception);
                $failed = true;
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
