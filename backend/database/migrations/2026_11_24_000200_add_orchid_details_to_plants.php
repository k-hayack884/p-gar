<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plants', function (Blueprint $table) {
            $table->string('purchase_label')->nullable();
            $table->string('scientific_name')->nullable();
            $table->string('hybrid_name')->nullable();
            $table->string('cultivation_group')->nullable();
            $table->string('pot_type', 20)->nullable();
            $table->string('pot_size', 100)->nullable();
            $table->string('growing_medium', 20)->nullable();
            $table->json('mixed_media')->nullable();
            $table->json('aliases')->nullable();
        });

        Schema::create('plant_search_names', function (Blueprint $table) {
            $table->foreignId('plant_id')->constrained()->cascadeOnDelete();
            $table->string('normalized_name')->index();
            $table->index('plant_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plant_search_names');

        Schema::table('plants', function (Blueprint $table) {
            $table->dropColumn([
                'purchase_label', 'scientific_name', 'hybrid_name', 'cultivation_group',
                'pot_type', 'pot_size', 'growing_medium', 'mixed_media', 'aliases',
            ]);
        });
    }
};
