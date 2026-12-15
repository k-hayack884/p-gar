<?php

namespace Tests\Feature\Orchid;

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PushAlertRollbackTest extends TestCase
{
    use DatabaseMigrations;

    public function test_down_restores_subscriptions(): void
    {
        $migration = require database_path('migrations/2026_12_15_000100_create_push_alert_storage.php');
        $migration->down();
        $this->assertFalse(Schema::hasTable('push_deliveries'));
        $this->assertFalse(Schema::hasTable('push_alert_windows'));
        $this->assertTrue(Schema::hasColumns('push_subscriptions', ['id', 'endpoint', 'endpoint_hash', 'p256dh', 'auth', 'active']));
        foreach (['deactivated_at', 'deactivation_reason', 'vapid_key_fingerprint', 'last_success_at',
            'last_failure_at', 'last_status_code', 'consecutive_failures'] as $column) {
            $this->assertFalse(Schema::hasColumn('push_subscriptions', $column));
        }
        $migration->up();
    }
}
