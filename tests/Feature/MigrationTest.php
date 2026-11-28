<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MigrationTest extends TestCase
{
    public function test_migrations_can_be_rolled_back_and_reapplied(): void
    {
        config(['database.connections.migration_check' => array_replace(config('database.connections.sqlite'), ['database' => ':memory:'])]);
        $options = ['--database' => 'migration_check', '--no-interaction' => true];

        $this->artisan('migrate', $options)->assertSuccessful();
        $tables = Schema::connection('migration_check')->getTableListing(schemaQualified: false);
        $this->artisan('migrate:rollback', $options)->assertSuccessful();

        $this->assertSame(['migrations'], Schema::connection('migration_check')->getTableListing(schemaQualified: false));

        $this->artisan('migrate', $options)->assertSuccessful();
        $this->assertEqualsCanonicalizing($tables, Schema::connection('migration_check')->getTableListing(schemaQualified: false));
        DB::purge('migration_check');
    }
}
