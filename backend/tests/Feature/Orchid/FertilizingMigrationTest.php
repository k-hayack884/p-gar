<?php

namespace Tests\Feature\Orchid;

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class FertilizingMigrationTest extends TestCase
{
    use DatabaseMigrations;

    public function test_rollback_removes_fertilizing_table_and_work_log_columns(): void
    {
        $columns = ['product_key', 'product_name'];
        $migration = require database_path('migrations/2026_11_26_000200_add_orchid_fertilizing.php');

        $this->assertTrue(Schema::hasTable('orchid_fertilizing_proposals'));
        $this->assertTrue(Schema::hasColumns('work_logs', $columns));

        $migration->down();

        try {
            $this->assertFalse(Schema::hasTable('orchid_fertilizing_proposals'));
            foreach ($columns as $column) {
                $this->assertFalse(Schema::hasColumn('work_logs', $column), $column);
            }
        } finally {
            // Restore the schema for the framework's migration teardown.
            $this->artisan('migrate:fresh')->assertSuccessful();
        }
    }
}
