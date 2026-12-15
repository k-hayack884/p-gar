<?php

namespace App\Console\Commands;

use App\Application\Services\Push\PushMessage;
use App\Application\Services\Push\PushOutcome;
use App\Application\Services\Push\PushRecipient;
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

        $this->line('Result: '.$result);

        return $result->outcome === PushOutcome::Sent ? self::SUCCESS : self::FAILURE;
    }
}
