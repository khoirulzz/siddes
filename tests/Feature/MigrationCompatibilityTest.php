<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class MigrationCompatibilityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // tests/bootstrap.php or server-bootstrap.php verifies isolation before
        // Laravel boots. No restored/production database is permitted here.
        $this->artisan('migrate:fresh', ['--force' => true])->assertSuccessful();
    }

    public function test_performance_indexes_reuse_equivalent_unique_indexes(): void
    {
        $indexes = array_filter(Schema::getIndexes('pbb_payment_requests'), fn ($index) => $index['columns'] === ['ticket_code']);
        $this->assertCount(1, $indexes);
        $this->assertTrue(array_values($indexes)[0]['unique']);
    }

    public function test_performance_migration_can_repeat_and_rollback_without_dropping_unique_indexes(): void
    {
        $migration = $this->migration('2026_02_20_000004_add_performance_indexes_to_core_tables.php');
        $migration->up();
        $migration->down();
        $this->assertTrue(Schema::hasIndex('pbb_payment_requests', ['ticket_code'], 'unique'));
        $this->assertFalse(Schema::hasIndex('news', 'news_created_at_idx'));
        $migration->up();
        $this->assertTrue(Schema::hasIndex('news', 'news_created_at_idx'));
    }

    public function test_legacy_nop_unique_is_replaced_by_yearly_constraint(): void
    {
        Schema::table('pbb_tax_objects', function (Blueprint $table): void {
            $table->dropUnique('pbb_tax_objects_nop_year_unique');
            $table->unique('nop', 'pbb_tax_objects_nop_unique');
        });
        $migration = $this->migration('2026_03_12_000002_restructure_pbb_tax_objects_for_yearly_sppt.php');
        $migration->up();
        $migration->up();
        $this->assertFalse(Schema::hasIndex('pbb_tax_objects', ['nop'], 'unique'));
        $this->assertTrue(Schema::hasIndex('pbb_tax_objects', ['nop', 'tax_year'], 'unique'));
        DB::table('pbb_tax_objects')->insert([$this->taxRow(2025), $this->taxRow(2026)]);
        $this->assertSame(2, DB::table('pbb_tax_objects')->count());
    }

    public function test_same_nop_and_year_remain_unique(): void
    {
        DB::table('pbb_tax_objects')->insert($this->taxRow(2026));
        $this->expectException(QueryException::class);
        DB::table('pbb_tax_objects')->insert($this->taxRow(2026));
    }

    public function test_yearly_constraint_rollback_uses_the_correct_drop_operation(): void
    {
        $migration = $this->migration('2026_03_12_000002_restructure_pbb_tax_objects_for_yearly_sppt.php');
        $migration->down();
        $this->assertFalse(Schema::hasIndex('pbb_tax_objects', ['nop', 'tax_year'], 'unique'));
        $migration->up();
        $this->assertTrue(Schema::hasIndex('pbb_tax_objects', ['nop', 'tax_year'], 'unique'));
    }

    public function test_normalization_backfill_handles_all_separators_and_reuses_existing_year_index(): void
    {
        $migration = $this->migration('2026_07_25_000001_add_nop_normalized_to_pbb_tax_objects.php');
        $migration->down();
        Schema::table('pbb_tax_objects', fn (Blueprint $table) => $table->index('tax_year', 'synthetic_legacy_tax_year_idx'));
        DB::table('pbb_tax_objects')->insert(array_replace($this->taxRow(2026), ['nop' => "(00)12A/3.4-5\t "]));
        $migration->up();
        $this->assertSame('0012345', DB::table('pbb_tax_objects')->value('nop_normalized'));
        $indexes = array_filter(Schema::getIndexes('pbb_tax_objects'), fn ($index) => $index['columns'] === ['tax_year']);
        $this->assertCount(1, $indexes);
        $migration->down();
        $this->assertTrue(Schema::hasIndex('pbb_tax_objects', 'synthetic_legacy_tax_year_idx'));
    }

    private function migration(string $file): object
    {
        return require database_path('migrations/'.$file);
    }

    public function test_normalization_rollback_preserves_a_pre_existing_standard_year_index(): void
    {
        $migration = $this->migration('2026_07_25_000001_add_nop_normalized_to_pbb_tax_objects.php');
        $migration->down();
        Schema::table('pbb_tax_objects', fn (Blueprint $table) => $table->index('tax_year', 'pbb_tax_objects_tax_year_index'));
        $migration->up();
        $migration->down();
        $this->assertTrue(Schema::hasIndex('pbb_tax_objects', 'pbb_tax_objects_tax_year_index'));
    }

    private function taxRow(int $year): array
    {
        return ['nop' => '001234567890123456', 'tax_name' => 'SYNTHETIC ONLY', 'tax_address' => 'TEST ADDRESS', 'tax_year' => $year, 'amount_due' => '10.25'];
    }

    public function test_foreign_key_lookup_indexes_match_the_source_and_rollback_preserves_existing_indexes(): void
    {
        $columns = [
            ['ai_generations', 'user_id'],
            ['land_transaction_files', 'land_transaction_id'],
            ['land_transaction_files', 'uploaded_by'],
            ['land_transactions', 'created_by'],
            ['population_documents', 'population_record_id'],
            ['population_import_runs', 'user_id'],
            ['website_settings', 'updated_by'],
        ];
        foreach ($columns as [$table, $column]) {
            $this->assertTrue(Schema::hasIndex($table, [$column]), $table.'.'.$column);
        }
        $migration = $this->migration('2026_12_03_000001_add_foreign_key_lookup_indexes.php');
        $migration->up();
        foreach ($columns as [$table, $column]) {
            $this->assertCount(1, array_filter(Schema::getIndexes($table), fn ($index) => $index['columns'] === [$column]));
        }
        $migration->down();
        foreach ($columns as [$table, $column]) {
            $this->assertSame(DB::getDriverName() === 'mysql', Schema::hasIndex($table, [$column]));
            $this->assertNotEmpty(Schema::getForeignKeys($table));
        }
        $migration->up();
    }
}
