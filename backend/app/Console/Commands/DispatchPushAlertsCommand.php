<?php

namespace App\Console\Commands;

use App\Application\UseCases\Orchid\AlertEvaluator;
use App\Application\UseCases\Orchid\DispatchAlertWindow;
use App\Domain\ValueObjects\UserId;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class DispatchPushAlertsCommand extends Command
{
    protected $signature = 'orchid:dispatch-push-alerts';

    protected $description = 'Evaluate current orchid risks and queue due notifications';

    public function handle(DispatchAlertWindow $dispatch): int
    {
        $evaluator = app(AlertEvaluator::class);
        $now = CarbonImmutable::now('Asia/Tokyo');
        foreach (DB::table('users')->select('id')->lazyById() as $row) {
            $user = new UserId($row->id);
            // A stored pending window alone is not fresh evidence of danger.
            foreach ($evaluator->windowsFor($user, $now)['windows'] as $window) {
                if ($window['level'] === 'danger') {
                    $dispatch->execute($user, $window, $now);
                }
            }
        }

        return self::SUCCESS;
    }
}
