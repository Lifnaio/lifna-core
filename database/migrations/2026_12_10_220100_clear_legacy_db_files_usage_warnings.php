<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Database and files used to be capped separately (1 GB / 10 GB) while the
// product sells one combined storage allowance. Clear the stale flags so the
// next hourly collection decides over_limit against the real allowance.
return new class extends Migration
{
    public function up(): void
    {
        DB::table('usage_records')
            ->where(fn ($q) => $q->where('db_warning', true)->orWhere('files_warning', true))
            ->update(['db_warning' => false, 'files_warning' => false]);

        DB::table('usage_records')
            ->where('over_limit', true)
            ->where('visits_warning', false)
            ->where('bandwidth_warning', false)
            ->update(['over_limit' => false]);
    }

    public function down(): void
    {
        // Flags are recomputed by the next usage collection; nothing to restore.
    }
};
