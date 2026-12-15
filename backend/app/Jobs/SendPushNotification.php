<?php

namespace App\Jobs;

use App\Application\Services\Push\PushMessage;
use App\Application\Services\Push\PushOutcome;
use App\Application\Services\Push\PushRecipient;
use App\Application\Services\Push\PushResult;
use App\Application\Services\Push\PushSender;
use App\Application\Services\Push\PushUrgency;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use stdClass;
use Throwable;

/**
 * 配信行1つを送る。受信者・購読・endpoint・鍵・payload はジョブに載せず、送る時に DB から読む。
 *
 * endpoint・p256dh・auth は PushRecipient の生成にだけ使う。文字列のまま他の関数へ渡さない
 * （例外トレースが先頭15文字を引数として出すため）。ログも書かない。
 * 予報系の列（push_alert_windows）は JST の壁時計、配信系の列（push_deliveries・push_subscriptions）は UTC。
 */
final class SendPushNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const TIMEOUT_SECONDS = 30;

    /** timeout を過ぎてからさらにこの秒数たった sending は再取得できる。 */
    public const CLAIM_MARGIN_SECONDS = 60;

    public const MAX_ATTEMPTS = 5;

    public const BASE_DELAY_SECONDS = 60;

    public const MAX_DELAY_SECONDS = 3600;

    /** 認証後に開く画面。 */
    public const URL = '/orchids';

    private const FORMAT = 'Y-m-d H:i:s';

    private const JST = 'Asia/Tokyo';

    public int $timeout = self::TIMEOUT_SECONDS;

    public function __construct(public readonly int $deliveryId) {}

    /** 回数は attempts で数える。tries は置かず、期限だけ窓の終了に合わせる。 */
    public function retryUntil(): DateTimeInterface
    {
        $end = DB::table('push_deliveries')
            ->join('push_alert_windows', 'push_alert_windows.id', '=', 'push_deliveries.alert_window_id')
            ->where('push_deliveries.id', $this->deliveryId)
            ->value('push_alert_windows.window_end');

        return $end === null ? Carbon::now() : Carbon::parse($end, self::JST);
    }

    public function handle(PushSender $sender): void
    {
        $claimedAt = $this->claim();
        if ($claimedAt === null) {
            $this->releaseUntilClaimable();

            return;
        }

        $delivery = DB::table('push_deliveries')->where('id', $this->deliveryId)->first();
        $window = DB::table('push_alert_windows')->where('id', $delivery->alert_window_id)->first();
        $subscription = DB::table('push_subscriptions')->where('id', $delivery->push_subscription_id)->first();

        if (! $this->stillValid($window, $subscription)) {
            $this->finish($claimedAt, ['status' => 'skipped']);

            return;
        }

        $message = new PushMessage(
            json_encode([
                'v' => 1,
                'kind' => 'move_required',
                'due_on' => $window->due_on,
                'tag' => 'window:'.$window->id,
                'url' => self::URL,
            ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            Carbon::parse($window->window_end, self::JST),
            PushUrgency::High,
            'window-'.$window->id,
        );
        // 410/404 で更新する行を特定するための値。p256dh は文字列で持ち回らず、ハッシュにする。
        $endpointHash = $subscription->endpoint_hash;
        $keyFingerprint = hash('sha256', $subscription->p256dh);

        try {
            $result = $sender->send(
                new PushRecipient($subscription->endpoint, $subscription->p256dh, $subscription->auth),
                $message,
            );
        } catch (Throwable $e) {
            $retrying = $this->afterTemporaryFailure($claimedAt, $delivery, $window, $subscription->id, null, null, blamesSubscription: false);
            if (! $retrying) {
                $this->fail($e);
            }

            throw $e;
        }

        match ($result->outcome) {
            PushOutcome::Sent => $this->afterSent($claimedAt, $subscription->id, $result),
            PushOutcome::Expired => $this->afterGone($claimedAt, $subscription->id, $endpointHash, $keyFingerprint, $result),
            PushOutcome::Failed => $this->afterPermanentFailure($claimedAt, $subscription->id, $delivery, $result),
            PushOutcome::Retry, PushOutcome::AuthError, PushOutcome::NotConfigured => $this->afterTemporaryFailure(
                $claimedAt,
                $delivery,
                $window,
                $subscription->id,
                $result->statusCode,
                $result->retryAfterSeconds,
                blamesSubscription: $result->outcome === PushOutcome::Retry,
            ),
        };
    }

    /** キューが諦めた時（窓の終了を過ぎた等）に、開いたままの行を閉じる。 */
    public function failed(?Throwable $exception = null): void
    {
        $this->openDeliveries()->update([
            'status' => $exception instanceof MaxAttemptsExceededException ? 'expired' : 'failed',
            'updated_at' => $this->nowUtc(),
        ]);
    }

    /**
     * 原子的な取得。pending で時刻が来た行か、timeout＋余裕を過ぎた sending だけを sending にする。
     *
     * @return ?string 取得した時刻（UTC）。取れなければ null
     */
    private function claim(): ?string
    {
        $now = Carbon::now()->utc();
        $nowUtc = $now->format(self::FORMAT);
        $staleBefore = $now->copy()->subSeconds(self::TIMEOUT_SECONDS + self::CLAIM_MARGIN_SECONDS)->format(self::FORMAT);

        $claimed = DB::table('push_deliveries')
            ->where('id', $this->deliveryId)
            ->where(function (Builder $query) use ($nowUtc, $staleBefore): void {
                $query->where(function (Builder $due) use ($nowUtc): void {
                    $due->where('status', 'pending')
                        ->where(fn (Builder $at) => $at->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', $nowUtc));
                })->orWhere(fn (Builder $stale) => $stale->where('status', 'sending')->where('claimed_at', '<', $staleBefore));
            })
            ->update(['status' => 'sending', 'claimed_at' => $nowUtc, 'updated_at' => $nowUtc]);

        return $claimed === 1 ? $nowUtc : null;
    }

    /** 取れなかった行が、あとで取れるようになるなら、その時刻までキューに戻す。 */
    private function releaseUntilClaimable(): void
    {
        $row = DB::table('push_deliveries')->where('id', $this->deliveryId)->first(['status', 'next_attempt_at', 'claimed_at']);
        $now = Carbon::now()->utc();
        $readyAt = match (true) {
            $row === null => null,
            $row->status === 'pending' && $row->next_attempt_at !== null => Carbon::parse($row->next_attempt_at, 'UTC'),
            $row->status === 'sending' && $row->claimed_at !== null => Carbon::parse($row->claimed_at, 'UTC')
                ->addSeconds(self::TIMEOUT_SECONDS + self::CLAIM_MARGIN_SECONDS + 1),
            default => null,
        };
        if ($readyAt !== null && $readyAt->greaterThan($now)) {
            $this->release((int) min(self::MAX_DELAY_SECONDS, $readyAt->getTimestamp() - $now->getTimestamp()));
        }
    }

    private function stillValid(?stdClass $window, ?stdClass $subscription): bool
    {
        if ($window === null || $subscription === null) {
            return false;
        }

        return (bool) $subscription->active
            && $subscription->deactivated_at === null
            && (int) $window->user_id === (int) $subscription->user_id
            && $window->window_end >= Carbon::now(self::JST)->format(self::FORMAT);
    }

    private function afterSent(string $claimedAt, int $subscriptionId, PushResult $result): void
    {
        $now = $this->nowUtc();
        DB::transaction(function () use ($claimedAt, $subscriptionId, $result, $now): void {
            $this->finish($claimedAt, ['status' => 'sent', 'sent_at' => $now, 'last_status_code' => $result->statusCode]);
            DB::table('push_subscriptions')->where('id', $subscriptionId)->update([
                'last_success_at' => $now,
                'last_status_code' => $result->statusCode,
                'consecutive_failures' => 0,
                'updated_at' => $now,
            ]);
        });
    }

    /**
     * 410/404。送信時に読んだ endpoint_hash と p256dh が今も同じ行だけを失効させる。
     * 比較は DB の関数を使わず、行を id でロックして読み直し、PHP で行う（MySQL と SQLite で同じ結果にする）。
     */
    private function afterGone(string $claimedAt, int $subscriptionId, ?string $endpointHash, string $keyFingerprint, PushResult $result): void
    {
        $now = $this->nowUtc();
        DB::transaction(function () use ($claimedAt, $subscriptionId, $endpointHash, $keyFingerprint, $result, $now): void {
            $this->finish($claimedAt, ['status' => 'failed', 'last_status_code' => $result->statusCode]);
            $current = DB::table('push_subscriptions')->where('id', $subscriptionId)->lockForUpdate()->first(['endpoint_hash', 'p256dh']);
            if ($current === null
                || $current->endpoint_hash !== $endpointHash
                || ! hash_equals($keyFingerprint, hash('sha256', $current->p256dh))) {
                return;
            }
            DB::table('push_subscriptions')
                ->where('id', $subscriptionId)
                ->update([
                    'active' => false,
                    'deactivated_at' => $now,
                    'deactivation_reason' => 'expired',
                    'endpoint_hash' => null,
                    'last_failure_at' => $now,
                    'last_status_code' => $result->statusCode,
                    'updated_at' => $now,
                ]);
        });
    }

    private function afterPermanentFailure(string $claimedAt, int $subscriptionId, stdClass $delivery, PushResult $result): void
    {
        $now = $this->nowUtc();
        DB::transaction(function () use ($claimedAt, $subscriptionId, $delivery, $result, $now): void {
            $this->finish($claimedAt, [
                'status' => 'failed',
                'attempts' => $delivery->attempts + 1,
                'last_status_code' => $result->statusCode,
            ]);
            $this->recordSubscriptionFailure($subscriptionId, $result->statusCode, $now);
        });
    }

    /**
     * 一時的な失敗。pending と next_attempt_at に戻してキューへ release する。
     * 回数の上限と窓の終了を超えるなら、戻さずに failed / expired にする。
     *
     * @return bool 再送を待つなら true
     */
    private function afterTemporaryFailure(
        string $claimedAt,
        stdClass $delivery,
        stdClass $window,
        int $subscriptionId,
        ?int $statusCode,
        ?int $retryAfterSeconds,
        bool $blamesSubscription = true,
    ): bool {
        $now = Carbon::now()->utc();
        $attempts = $delivery->attempts + 1;
        $delay = (int) min(
            self::MAX_DELAY_SECONDS,
            max(self::BASE_DELAY_SECONDS * (2 ** ($attempts - 1)), $retryAfterSeconds ?? 0),
        );
        $next = $now->copy()->addSeconds($delay);

        $status = match (true) {
            $next->greaterThan(Carbon::parse($window->window_end, self::JST)) => 'expired',
            $attempts >= self::MAX_ATTEMPTS => 'failed',
            default => 'pending',
        };
        $values = ['status' => $status, 'attempts' => $attempts, 'last_status_code' => $statusCode];
        if ($status === 'pending') {
            $values += ['next_attempt_at' => $next->format(self::FORMAT), 'claimed_at' => null];
        }

        DB::transaction(function () use ($claimedAt, $values, $blamesSubscription, $subscriptionId, $statusCode, $now): void {
            $this->finish($claimedAt, $values);
            if ($blamesSubscription) {
                $this->recordSubscriptionFailure($subscriptionId, $statusCode, $now->format(self::FORMAT));
            }
        });

        if ($status === 'pending') {
            $this->release($delay);
        }

        return $status === 'pending';
    }

    private function recordSubscriptionFailure(int $subscriptionId, ?int $statusCode, string $now): void
    {
        DB::table('push_subscriptions')->where('id', $subscriptionId)->update([
            'last_failure_at' => $now,
            'last_status_code' => $statusCode,
            'consecutive_failures' => DB::raw('consecutive_failures + 1'),
            'updated_at' => $now,
        ]);
    }

    /** 自分の取得（claimed_at）がまだ有効な行だけを更新する。再取得された行は上書きしない。 */
    private function finish(string $claimedAt, array $values): void
    {
        DB::table('push_deliveries')
            ->where('id', $this->deliveryId)
            ->where('status', 'sending')
            ->where('claimed_at', $claimedAt)
            ->update($values + ['updated_at' => $this->nowUtc()]);
    }

    private function openDeliveries(): Builder
    {
        return DB::table('push_deliveries')->where('id', $this->deliveryId)->whereIn('status', ['pending', 'sending']);
    }

    private function nowUtc(): string
    {
        return Carbon::now()->utc()->format(self::FORMAT);
    }
}
