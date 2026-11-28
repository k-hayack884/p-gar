<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orchid_condition_epochs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('plant_id')->constrained()->cascadeOnDelete();
            $table->dateTime('started_at');
            $table->unsignedBigInteger('version');
            $table->unsignedBigInteger('zone_id')->nullable();
            $table->unsignedBigInteger('site_id')->nullable();
            $table->json('pot_snapshot')->nullable();
            $table->boolean('certain');
            $table->unique(['plant_id', 'version']);
            $table->index(['plant_id', 'started_at']);
        });

        Schema::table('observations', function (Blueprint $table): void {
            $table->uuid('client_uuid')->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('observations', function (Blueprint $table): void {
            $table->dropUnique(['client_uuid']);
            $table->dropColumn('client_uuid');
        });
        Schema::dropIfExists('orchid_condition_epochs');
    }
};
