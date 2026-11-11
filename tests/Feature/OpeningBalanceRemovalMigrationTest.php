<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class OpeningBalanceRemovalMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        if (DB::connection()->getDatabaseName() !== ':memory:') {
            throw new RuntimeException('Migration fixtures require an isolated in-memory database.');
        }

        (require database_path('migrations/2026_01_10_000000_create_coa_opening_balances_table.php'))->up();
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_11_06_010000_remove_coa_opening_balances_table.php');
    }

    public function test_empty_table_can_be_removed_without_affecting_other_tables(): void
    {
        DB::statement('CREATE TABLE financial_sentinel (id INTEGER PRIMARY KEY, amount BIGINT NOT NULL)');
        DB::table('financial_sentinel')->insert(['id' => 1, 'amount' => 11913294]);
        $before = DB::table('financial_sentinel')->get()->toJson();

        $this->migration()->up();
        $this->assertFalse(Schema::hasTable('coa_opening_balances'));
        $this->assertSame($before, DB::table('financial_sentinel')->get()->toJson());
        $this->migration()->up();
        $this->assertFalse(Schema::hasTable('coa_opening_balances'));
    }

    public function test_populated_table_is_preserved_and_removal_fails_explicitly(): void
    {
        // Even a zero-valued historical record must not be silently discarded.
        DB::table('coa_opening_balances')->insert([
            'kode_akun' => '111', 'as_of_date' => '2026-01-01', 'amount' => 0,
            'notes' => 'Preserve historical evidence', 'created_by' => 7, 'updated_by' => 8,
        ]);
        $before = DB::table('coa_opening_balances')->get()->toJson();

        try {
            $this->migration()->up();
            $this->fail('A populated table must not be removed.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('the table contains records', $error->getMessage());
        }

        $this->assertTrue(Schema::hasTable('coa_opening_balances'));
        $this->assertSame($before, DB::table('coa_opening_balances')->get()->toJson());
    }

    public function test_rollback_restores_original_columns_indexes_and_empty_state(): void
    {
        $columns = Schema::getColumns('coa_opening_balances');
        $indexes = Schema::getIndexes('coa_opening_balances');
        $this->migration()->up();
        $this->migration()->down();

        $this->assertSame($columns, Schema::getColumns('coa_opening_balances'));
        $this->assertSame($indexes, Schema::getIndexes('coa_opening_balances'));
        $this->assertDatabaseCount('coa_opening_balances', 0);
        $this->assertSame([], Schema::getForeignKeys('coa_opening_balances'));
        DB::table('coa_opening_balances')->insert([
            'kode_akun' => '111', 'as_of_date' => '2026-01-01', 'amount' => -100,
        ]);
        $row = DB::table('coa_opening_balances')->first();
        $this->assertSame(-100, $row->amount);
        $this->assertNull($row->notes);
        $this->assertNull($row->created_by);
        $this->assertNull($row->updated_by);
        $this->assertNull($row->created_at);
        $this->assertNull($row->updated_at);
    }

    public function test_rollback_never_overwrites_an_existing_table_or_its_records(): void
    {
        DB::table('coa_opening_balances')->insert([
            'kode_akun' => '111', 'as_of_date' => '2026-01-01', 'amount' => 500,
        ]);
        $before = DB::table('coa_opening_balances')->get()->toJson();
        $this->migration()->down();
        $this->assertSame($before, DB::table('coa_opening_balances')->get()->toJson());
    }

    public function test_restored_schema_enforces_account_and_date_uniqueness(): void
    {
        $this->migration()->up();
        $this->migration()->down();
        $row = ['kode_akun' => '111', 'as_of_date' => '2026-01-01', 'amount' => 100];
        DB::table('coa_opening_balances')->insert($row);
        $this->expectException(QueryException::class);
        DB::table('coa_opening_balances')->insert($row);
    }
}
