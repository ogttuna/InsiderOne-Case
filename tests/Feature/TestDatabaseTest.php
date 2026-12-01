<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PDOException;
use Tests\TestCase;

class TestDatabaseTest extends TestCase
{
    use RefreshDatabase;

    public function test_suite_runs_against_the_dedicated_postgres_test_database_and_role(): void
    {
        $connection = DB::connection();

        $this->assertSame('pgsql', $connection->getDriverName());
        $this->assertSame('campaign_composer_test', $connection->scalar('select current_database()'));
        $this->assertSame('campaign_composer_test', $connection->scalar('select current_user'));
    }

    public function test_test_credentials_cannot_connect_to_the_development_database(): void
    {
        $developmentDatabase = Str::beforeLast((string) DB::connection()->getDatabaseName(), '_test');
        config(['database.connections.development_probe' => [
            ...config('database.connections.pgsql'),
            'database' => $developmentDatabase,
        ]]);

        try {
            DB::connection('development_probe')->select('select 1');
            $this->fail("Test credentials were able to connect to [{$developmentDatabase}].");
        } catch (PDOException $exception) {
            $this->assertStringContainsString('permission denied for database', $exception->getMessage());
        } finally {
            DB::purge('development_probe');
        }
    }

    public function test_database_queue_table_is_migrated(): void
    {
        $this->assertTrue(Schema::hasTable('jobs'));
        $this->assertTrue(Schema::hasTable('failed_jobs'));
    }
}
