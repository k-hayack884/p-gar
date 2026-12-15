<?php

namespace Tests\Feature\Orchid;

use App\Models\PushAlertWindow;
use App\Models\PushDelivery;
use App\Models\PushSubscription;
use Database\Factories\UserFactory;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PushAlertStorageTest extends TestCase
{
    use RefreshDatabase;

    private function delivery(): PushDelivery
    {
        $user = UserFactory::new()->create();
        $site = DB::table('sites')->insertGetId(['user_id' => $user->id, 'name' => 'site']);
        $window = PushAlertWindow::create([
            'user_id' => $user->id, 'site_id' => $site, 'kind' => 'cold', 'level' => 'danger',
            'window_start' => '2026-12-16 00:30:00', 'window_end' => '2026-12-16 06:00:00',
            'due_on' => '2026-12-16', 'notify_after' => '2026-12-15 00:30:00',
            'decision_source' => 'rule', 'rule_version' => 'v1',
        ]);
        $subscription = PushSubscription::create([
            'user_id' => $user->id, 'endpoint' => 'https://example.invalid', 'p256dh' => 'test', 'auth' => 'test',
        ]);

        return $window->deliveries()->create(['push_subscription_id' => $subscription->id])->refresh();
    }

    public function test_defaults_and_jst_round_trip(): void
    {
        $delivery = $this->delivery();
        $this->assertSame('pending', $delivery->status);
        $this->assertSame(0, $delivery->attempts);
        $subscription = $delivery->pushSubscription;
        $this->assertTrue($subscription->active);
        $this->assertSame(0, $subscription->consecutive_failures);
        $this->assertTrue($subscription->deliveries()->sole()->is($delivery));
        $this->assertSame('2026-12-16 00:30:00', $delivery->alertWindow->window_start);
        $this->assertSame('2026-12-16', $delivery->alertWindow->due_on);
    }

    public function test_unique_window_subscription_pair(): void
    {
        $delivery = $this->delivery();
        $other = $delivery->pushSubscription->replicate();
        $other->save();
        $delivery->alertWindow->deliveries()->create(['push_subscription_id' => $other->id]);
        $window = $delivery->alertWindow->replicate();
        $window->save();
        $window->deliveries()->create(['push_subscription_id' => $delivery->push_subscription_id]);

        $this->expectException(UniqueConstraintViolationException::class);
        $delivery->replicate()->save();
    }

    public function test_user_cascade(): void
    {
        // 拠点・購読経由の連鎖だけで削除できる場合も、利用者への直接の外部キーを検査する。
        $foreign = collect(Schema::getForeignKeys('push_alert_windows'))->firstWhere('columns', ['user_id']);
        $this->assertNotNull($foreign);
        $this->assertSame('users', $foreign['foreign_table']);
        $this->assertSame('cascade', $foreign['on_delete']);

        $delivery = $this->delivery();
        DB::table('users')->where('id', $delivery->alertWindow->user_id)->delete();
        $this->assertDatabaseCount('push_alert_windows', 0);
        $this->assertDatabaseCount('push_deliveries', 0);
        $this->assertDatabaseCount('push_subscriptions', 0);
    }

    public function test_site_cascade(): void
    {
        $delivery = $this->delivery();
        DB::table('sites')->where('id', $delivery->alertWindow->site_id)->delete();
        $this->assertDatabaseCount('push_alert_windows', 0);
        $this->assertDatabaseCount('push_deliveries', 0);
        $this->assertDatabaseCount('push_subscriptions', 1);
    }

    public function test_subscription_cascade(): void
    {
        $this->delivery()->pushSubscription->delete();
        $this->assertDatabaseCount('push_deliveries', 0);
        $this->assertDatabaseCount('push_alert_windows', 1);
    }

    public function test_window_indexes_and_jst_columns(): void
    {
        $table = 'push_alert_windows';
        $this->assertTrue(Schema::hasIndex($table, ['user_id', 'site_id', 'kind', 'window_end']));
        $this->assertTrue(Schema::hasIndex($table, ['notified_at', 'notify_after']));
        $columns = collect(Schema::getColumns($table))->keyBy('name');
        foreach (['window_start', 'window_end', 'due_on', 'notify_after', 'deliver_after', 'notified_at'] as $name) {
            $this->assertSame($name === 'due_on' ? 'date' : 'datetime', $columns[$name]['type']);
            $this->assertSame('JST', $columns[$name]['comment']);
            $this->assertSame(in_array($name, ['deliver_after', 'notified_at'], true), $columns[$name]['nullable']);
        }
        $this->assertSame("enum('cold','heat')", $columns['kind']['type']);
        $this->assertSame("enum('danger')", $columns['level']['type']);
        $this->assertSame("enum('rule','rule+ai')", $columns['decision_source']['type']);
        $this->assertFalse($columns['rule_version']['nullable']);
    }

    public function test_delivery_and_subscription_types(): void
    {
        $delivery = collect(Schema::getColumns('push_deliveries'))->keyBy('name');
        $subscription = collect(Schema::getColumns('push_subscriptions'))->keyBy('name');
        $this->assertSame("enum('pending','sending','sent','expired','failed','skipped')", $delivery['status']['type']);
        $this->assertSame('int unsigned', $delivery['attempts']['type']);
        $this->assertSame('int unsigned', $subscription['consecutive_failures']['type']);
        $this->assertSame("enum('user','transferred','expired')", $subscription['deactivation_reason']['type']);
        $this->assertTrue($subscription['deactivation_reason']['nullable']);
        $this->assertSame('varchar(64)', $subscription['vapid_key_fingerprint']['type']);
        $this->assertTrue($subscription['vapid_key_fingerprint']['nullable']);
        foreach ([$delivery, $subscription] as $columns) {
            $this->assertSame('smallint unsigned', $columns['last_status_code']['type']);
            $this->assertTrue($columns['last_status_code']['nullable']);
        }
        foreach (['next_attempt_at', 'claimed_at', 'sent_at', 'deactivated_at', 'last_success_at', 'last_failure_at'] as $name) {
            $column = $delivery[$name] ?? $subscription[$name];
            $this->assertSame('datetime', $column['type']);
            $this->assertTrue($column['nullable']);
        }
    }
}
