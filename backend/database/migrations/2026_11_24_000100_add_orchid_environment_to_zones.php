<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('zones', function (Blueprint $table): void {
            $table->string('exposure', 20)->nullable();
            $table->string('rain_exposure', 20)->nullable();
            $table->unsignedTinyInteger('shade_percentage')->nullable();
            $table->string('wind_exposure', 20)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('zones', function (Blueprint $table): void {
            $table->dropColumn(['exposure', 'rain_exposure', 'shade_percentage', 'wind_exposure']);
        });
    }
};
