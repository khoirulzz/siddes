<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Repair previously applied backfills and manual edits whose derived
        // column was discarded by mass assignment. Never alter the raw NOP.
        DB::table('pbb_tax_objects')->select(['id', 'nop', 'nop_normalized'])
            ->chunkById(200, function ($rows): void {
                foreach ($rows as $row) {
                    $normalized = preg_replace('/\D+/', '', (string) $row->nop) ?? '';
                    if ($row->nop_normalized !== $normalized) {
                        DB::table('pbb_tax_objects')->where('id', $row->id)->where('nop', $row->nop)
                            ->update(['nop_normalized' => $normalized]);
                    }
                }
            });
    }

    public function down(): void
    {
        // The original incorrect derived values cannot be reconstructed.
        // Retain correct values; raw NOPs, IDs, amounts and schema are unchanged.
    }
};
