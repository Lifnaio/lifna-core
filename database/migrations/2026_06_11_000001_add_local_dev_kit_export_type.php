<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        DB::statement("ALTER TABLE data_export_requests MODIFY type ENUM('account_data','site_db','site_files','site_code','full_site','local_dev_kit') NOT NULL DEFAULT 'site_db'");
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        DB::statement("ALTER TABLE data_export_requests MODIFY type ENUM('account_data','site_db','site_files','site_code','full_site') NOT NULL DEFAULT 'site_db'");
    }
};
