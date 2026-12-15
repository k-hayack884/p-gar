<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('push_subscriptions', function (Blueprint $table) {
            $table->dateTime('deactivated_at')->nullable()->comment('UTC');
            $table->enum('deactivation_reason', ['user', 'transferred', 'expired'])->nullable();
            $table->string('vapid_key_fingerprint', 64)->nullable();
            $table->dateTime('last_success_at')->nullable()->comment('UTC');
            $table->dateTime('last_failure_at')->nullable()->comment('UTC');
            $table->unsignedSmallInteger('last_status_code')->nullable();
            $table->unsignedInteger('consecutive_failures')->default(0);
        });

        Schema::create('push_alert_windows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->enum('kind', ['cold', 'heat']);
            $table->enum('level', ['danger']);
            $table->dateTime('window_start')->comment('JST');
            $table->dateTime('window_end')->comment('JST');
            $table->date('due_on')->comment('JST');
            $table->dateTime('notify_after')->comment('JST');
            $table->dateTime('deliver_after')->nullable()->comment('JST');
            $table->dateTime('notified_at')->nullable()->comment('JST');
            $table->enum('decision_source', ['rule', 'rule+ai']);
            $table->string('rule_version');
            $table->string('model_version')->nullable();
            $table->string('prompt_version')->nullable();
            $table->json('evidence_refs')->nullable();
            $table->json('reason_codes')->nullable();
            $table->string('note', 255)->nullable();
            $table->timestamps();

            $table->index(['user_id', 'site_id', 'kind', 'window_end'], 'push_window_lookup');
            $table->index(['notified_at', 'notify_after'], 'push_window_pending');
        });

        Schema::create('push_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('alert_window_id')->constrained('push_alert_windows')->cascadeOnDelete();
            $table->foreignId('push_subscription_id')->constrained()->cascadeOnDelete();
            $table->enum('status', ['pending', 'sending', 'sent', 'expired', 'failed', 'skipped'])->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->dateTime('next_attempt_at')->nullable()->comment('UTC');
            $table->dateTime('claimed_at')->nullable()->comment('UTC');
            $table->unsignedSmallInteger('last_status_code')->nullable();
            $table->dateTime('sent_at')->nullable()->comment('UTC');
            $table->timestamps();
            $table->unique(['alert_window_id', 'push_subscription_id'], 'push_delivery_window_subscription');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('push_deliveries');
        Schema::dropIfExists('push_alert_windows');
        Schema::table('push_subscriptions', function (Blueprint $table) {
            $table->dropColumn([
                'deactivated_at', 'deactivation_reason', 'vapid_key_fingerprint',
                'last_success_at', 'last_failure_at', 'last_status_code', 'consecutive_failures',
            ]);
        });
    }
};
