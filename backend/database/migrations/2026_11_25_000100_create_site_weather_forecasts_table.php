<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_weather_forecasts', function (Blueprint $table) {
            $table->foreignId('site_id')->primary()->constrained()->cascadeOnDelete();
            $table->json('hourly')->nullable();
            $table->dateTime('last_success_at', 6)->nullable();
            $table->dateTime('last_failure_at', 6)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_weather_forecasts');
    }
};
