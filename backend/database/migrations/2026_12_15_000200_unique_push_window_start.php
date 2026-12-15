<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('push_alert_windows', function (Blueprint $table) {
            $table->unique(['user_id', 'site_id', 'kind', 'window_start'], 'push_window_start_unique');
        });
    }

    public function down(): void
    {
        if (! Schema::hasIndex('push_alert_windows', 'push_window_start_unique')) {
            return;
        }

        Schema::table('push_alert_windows', function (Blueprint $table) {
            $table->dropUnique('push_window_start_unique');
        });
    }
};
