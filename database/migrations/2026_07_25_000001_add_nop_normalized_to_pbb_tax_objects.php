<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pbb_tax_objects', function (Blueprint $table) {
            $table->string('nop_normalized', 40)->nullable()->after('nop');
        });

        // Use the same digits-only rule on every engine, including tabs and
        // separators not covered by the old SQL REPLACE expression.
        DB::table('pbb_tax_objects')->select(['id', 'nop'])->chunkById(200, function ($rows): void {
            foreach ($rows as $row) {
                DB::table('pbb_tax_objects')->where('id', $row->id)->update([
                    'nop_normalized' => preg_replace('/\D+/', '', (string) $row->nop) ?? '',
                ]);
            }
        });

        Schema::table('pbb_tax_objects', function (Blueprint $table) {
            $table->index('nop_normalized');
            if (! Schema::hasIndex('pbb_tax_objects', ['tax_year'])) {
                $table->index('tax_year', 'pbb_tax_objects_tax_year_lookup_idx');
            }
        });
    }

    public function down(): void
    {
        Schema::table('pbb_tax_objects', function (Blueprint $table) {
            foreach (['pbb_tax_objects_nop_normalized_index', 'pbb_tax_objects_tax_year_lookup_idx'] as $name) {
                if (Schema::hasIndex('pbb_tax_objects', $name)) {
                    $table->dropIndex($name);
                }
            }
            $table->dropColumn('nop_normalized');
        });
    }
};
