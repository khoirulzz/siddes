<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // InnoDB created these referencing-column indexes implicitly. PostgreSQL
    // requires explicit indexes to retain the source's lookup/delete behavior.
    private const INDEXES = [
        ['ai_generations', 'user_id'],
        ['land_transaction_files', 'land_transaction_id'],
        ['land_transaction_files', 'uploaded_by'],
        ['land_transactions', 'created_by'],
        ['population_documents', 'population_record_id'],
        ['population_import_runs', 'user_id'],
        ['website_settings', 'updated_by'],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as [$table, $column]) {
            $covered = false;
            foreach (Schema::getIndexes($table) as $index) {
                if (($index['columns'][0] ?? null) === $column && in_array($index['type'], [null, 'btree'], true)) {
                    $covered = true;
                }
            }
            if (! $covered) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($column, $table.'_'.$column.'_fk_lookup_idx'));
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as [$table, $column]) {
            $name = $table.'_'.$column.'_fk_lookup_idx';
            foreach (Schema::getIndexes($table) as $index) {
                if ($index['name'] === $name && $index['columns'] === [$column] && ! $index['unique'] && ! $index['primary']) {
                    Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex($name));
                }
            }
        }
    }
};
