<?php

namespace App\Application\UseCases\Orchid;

use App\Domain\ValueObjects\UserId;
use App\Jobs\SendPushNotification;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class DispatchAlertWindow
{
    public function execute(UserId $user, array $window, CarbonImmutable $now): void
    {
        DB::transaction(function () use ($user, $window, $now) {
            // Serialize even the first insert, when no window row exists to lock.
            $site = DB::table('sites')->where('user_id', $user->value)
                ->where('id', $window['site_id'])->lockForUpdate()->first(['id']);
            if (! $site) {
                return;
            }

            $identity = ['user_id' => $user->value, 'site_id' => $site->id, 'kind' => $window['kind']];
            $start = CarbonImmutable::parse($window['window_start'])->setTimezone('Asia/Tokyo');
            $end = CarbonImmutable::parse($window['window_end'])->setTimezone('Asia/Tokyo');
            $matches = DB::table('push_alert_windows')->where($identity)
                ->where('window_start', '<=', $end->addHours(3)->toDateTimeString())
                ->where('window_end', '>=', $start->subHours(3)->toDateTimeString())
                ->orderBy('window_start')->lockForUpdate()->get();

            $pending = $matches->whereNull('notified_at');
            $sent = $matches->whereNotNull('notified_at')->last();
            foreach ($matches as $row) {
                $end = $end->max(CarbonImmutable::parse($row->window_end, 'Asia/Tokyo'));
                $start = $start->min(CarbonImmutable::parse($row->window_start, 'Asia/Tokyo'));
            }

            // A revised forecast can bridge multiple pending intervals.
            $keep = $sent ?? $pending->first();
            if ($pending->isNotEmpty()) {
                DB::table('push_alert_windows')->whereIn('id', $pending->pluck('id'))
                    ->where('id', '!=', $keep->id)->whereNull('notified_at')->delete();
            }
            if ($sent) {
                if ($sent->window_end < $end->toDateTimeString()) {
                    DB::table('push_alert_windows')->where('id', $sent->id)->update(['window_end' => $end->toDateTimeString()]);
                }

                return;
            }

            $notify = $now->max($start->subHours(24));
            $deliver = $this->deliveryTime($notify, $start);
            $attributes = [
                'window_start' => $start->toDateTimeString(),
                'window_end' => $end->toDateTimeString(),
                'due_on' => $start->toDateString(),
                'notify_after' => $notify->toDateTimeString(),
                'deliver_after' => $deliver->toDateTimeString(),
                'level' => $window['level'],
                'decision_source' => $window['decision_source'],
                'rule_version' => $window['rule_version'],
                'model_version' => $window['model_version'] ?? null,
                'prompt_version' => $window['prompt_version'] ?? null,
                'reason_codes' => json_encode($window['reason_codes'], JSON_THROW_ON_ERROR),
                'evidence_refs' => json_encode($window['evidence_refs'], JSON_THROW_ON_ERROR),
                'note' => $window['note'] ?? null,
                'updated_at' => $now->utc(),
            ];
            if ($keep) {
                $id = $keep->id;
                DB::table('push_alert_windows')->where('id', $id)->update($attributes);
            } else {
                $id = DB::table('push_alert_windows')->insertGetId($identity + $attributes + ['created_at' => $now->utc()]);
            }

            if ($deliver <= $now && $end > $now) {
                $this->enqueue($user, $id, $now);
            }
        }, 3);
    }

    private function deliveryTime(CarbonImmutable $notify, CarbonImmutable $start): CarbonImmutable
    {
        if ($start <= $notify->addHours(6) || ($notify->hour >= 7 && $notify->hour < 22)) {
            return $notify;
        }

        return ($notify->hour >= 22 ? $notify->addDay() : $notify)->setTime(7, 0);
    }

    private function enqueue(UserId $user, int $id, CarbonImmutable $now): void
    {
        $subscriptions = DB::table('push_subscriptions')->where('user_id', $user->value)
            ->where('active', true)
            ->whereNull('deactivated_at')->orderBy('id')->sharedLock()->pluck('id');
        if ($subscriptions->isEmpty()) {
            return;
        }

        $utc = $now->utc();
        foreach ($subscriptions as $subscription) {
            $deliveryId = DB::table('push_deliveries')->insertGetId([
                'alert_window_id' => $id,
                'push_subscription_id' => $subscription,
                'next_attempt_at' => $utc,
                'created_at' => $utc,
                'updated_at' => $utc,
            ]);
            SendPushNotification::dispatch($deliveryId)->afterCommit();
        }
        DB::table('push_alert_windows')->where('id', $id)->update(['notified_at' => $now->toDateTimeString()]);
    }
}
