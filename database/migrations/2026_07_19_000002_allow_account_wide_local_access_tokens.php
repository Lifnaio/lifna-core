<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE local_access_tokens MODIFY site_id BIGINT UNSIGNED NULL');
            DB::statement('ALTER TABLE local_access_tokens MODIFY environment_id BIGINT UNSIGNED NULL');
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::table('local_access_tokens')
                ->whereNull('site_id')
                ->orWhereNull('environment_id')
                ->delete();

            DB::statement('ALTER TABLE local_access_tokens MODIFY site_id BIGINT UNSIGNED NOT NULL');
            DB::statement('ALTER TABLE local_access_tokens MODIFY environment_id BIGINT UNSIGNED NOT NULL');
        }
    }
};
