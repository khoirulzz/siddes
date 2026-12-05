<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }
        $installed = DB::selectOne("SELECT n.nspname FROM pg_extension e JOIN pg_namespace n ON n.oid = e.extnamespace WHERE e.extname = 'unaccent'");
        if ($installed && $installed->nspname !== 'public') {
            throw new RuntimeException('Text search requires unaccent in the public schema; review the existing extension installation.');
        }
        DB::statement('CREATE EXTENSION IF NOT EXISTS unaccent WITH SCHEMA public');
    }

    public function down(): void
    {
        // Keep this shared extension: rollback must not drop a pre-existing
        // installation or functions used by other objects. No CASCADE cleanup.
    }
};
