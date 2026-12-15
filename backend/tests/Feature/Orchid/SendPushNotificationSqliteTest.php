<?php

namespace Tests\Feature\Orchid;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * SendPushNotificationTest を SQLite のインメモリ接続でそのまま走らせる。
 * ジョブが MySQL の関数（SHA2 など）に依存していないことを固定する。
 */
class SendPushNotificationSqliteTest extends SendPushNotificationTest
{
    /** RefreshDatabaseState::$migrated は MySQL の試験が立てる。SQLite には効かないので自前で持つ。 */
    private static bool $sqliteMigrated = false;

    public function createApplication()
    {
        $app = parent::createApplication();
        $app['config']->set('database.default', 'sqlite');
        $app['config']->set('database.connections.sqlite.database', ':memory:');
        // failed_jobs の書き込み先は env('DB_CONNECTION')（phpunit.xml では mysql）を見るので、SQLite へ向ける。
        $app['config']->set('queue.failed.database', 'sqlite');

        return $app;
    }

    protected function refreshTestDatabase()
    {
        if (! self::$sqliteMigrated) {
            $this->artisan('migrate:fresh', $this->migrateFreshUsing());
            $this->app[Kernel::class]->setArtisan(null);
            self::$sqliteMigrated = true;
        }

        $this->beginDatabaseTransaction();
    }

    public function test_this_class_runs_on_sqlite_where_sha2_does_not_exist(): void
    {
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', DB::connection()->getDatabaseName());

        try {
            DB::select('select SHA2(?, 256)', ['x']);
            $this->fail('SHA2 must be unavailable here, or this class proves nothing.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('no such function: SHA2', $e->getMessage());
        }
    }
}
