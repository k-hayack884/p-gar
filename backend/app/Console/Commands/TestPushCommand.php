<?php

namespace App\Console\Commands;

use App\Application\Services\Push\PushMessage;
use App\Application\Services\Push\PushOutcome;
use App\Application\Services\Push\PushRecipient;
use App\Application\Services\Push\PushResult;
use App\Application\Services\Push\PushSender;
use App\Application\Services\Push\PushUrgency;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** 管理者が手元で確認するための1回送信。窓も配信行も作らず、購読の状態も変えない。 */
final class TestPushCommand extends Command
{
    protected $signature = 'orchid:test-push {subscription : Push subscription ID}';

    protected $description = 'Send one fixed test notification to a push subscription';

    public function handle(PushSender $sender): int
    {
        $id = $this->argument('subscription');
        if (! is_string($id) || ! ctype_digit($id)) {
            $this->error('The subscription ID must be a number.');

            return self::FAILURE;
        }

        $subscription = DB::table('push_subscriptions')->where('id', (int) $id)->first();
        if ($subscription === null) {
            $this->error('Subscription not found.');

            return self::FAILURE;
        }
        if (! $subscription->active || $subscription->deactivated_at !== null) {
            $this->error('Subscription is not active.');

            return self::FAILURE;
        }

        $message = new PushMessage(
            json_encode([
                'v' => 1,
                'kind' => 'move_required',
                'due_on' => Carbon::now('Asia/Tokyo')->format('Y-m-d'),
                'tag' => 'test-push',
                'url' => '/orchids',
            ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            Carbon::now()->addMinutes(5),
            PushUrgency::Normal,
            'test-push',
        );
        $result = $sender->send(
            new PushRecipient($subscription->endpoint, $subscription->p256dh, $subscription->auth),
            $message,
        );

        $this->line($this->describe($result));

        return $result->outcome === PushOutcome::Sent ? self::SUCCESS : self::FAILURE;
    }

    /**
     * 届かない時の切り分け用に、成功・失効・失敗を日本語1行で示す。
     * 出すのは HTTP ステータスの範囲と購読の状態だけ（送信先の理由文・endpoint・鍵・payload は出さない）。
     */
    private function describe(PushResult $result): string
    {
        // 使えない購読は送る前に断っているので、ここへ来た購読は有効のまま。この確認では状態を更新しない。
        $state = '購読の状態: 有効';

        return match ($result->outcome) {
            PushOutcome::Sent => "成功: 送信しました。{$state}",
            PushOutcome::Expired => "失効: 購読は失効しています（{$this->statusRange($result->statusCode)}）。{$state}（この確認では更新しません）",
            default => "失敗: 送信できませんでした（{$this->statusRange($result->statusCode)}）。{$state}",
        };
    }

    private function statusRange(?int $statusCode): string
    {
        return match (true) {
            $statusCode === null => 'HTTP ステータスなし',
            $statusCode >= 400 && $statusCode < 500 => 'HTTP 4xx',
            $statusCode >= 500 && $statusCode < 600 => 'HTTP 5xx',
            default => 'HTTP その他',
        };
    }
}
