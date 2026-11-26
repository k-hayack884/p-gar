<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('work_logs', function (Blueprint $table): void {
            $table->string('product_key', 40)->nullable();
            $table->string('product_name', 100)->nullable();
        });

        Schema::create('orchid_fertilizing_proposals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('plant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('fingerprint', 64);
            $table->json('payload');
            $table->dateTime('calculated_at');
            $table->unique(['plant_id', 'user_id', 'fingerprint']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orchid_fertilizing_proposals');
        Schema::table('work_logs', function (Blueprint $table): void {
            $table->dropColumn(['product_key', 'product_name']);
        });
    }
};
