<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (! in_array(DB::connection()->getDriverName(), ['pgsql', 'sqlite'], true)) {
            // MySQL keeps its existing, case-insensitive users_email_unique index.
            return;
        }

        $collision = DB::table('users')->selectRaw('LOWER(email) AS email_key')
            ->groupByRaw('LOWER(email)')->havingRaw('COUNT(*) > 1')->exists();
        if ($collision) {
            // Never print account identities or choose an account to merge/delete.
            throw new RuntimeException('Case-equivalent account emails must be resolved before this migration. No account data was changed.');
        }

        DB::statement('CREATE UNIQUE INDEX users_email_case_insensitive_unique ON users (LOWER(email))');
    }

    public function down(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['pgsql', 'sqlite'], true)) {
            DB::statement('DROP INDEX IF EXISTS users_email_case_insensitive_unique');
        }
    }
};
