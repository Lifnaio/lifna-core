<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'sqlite') {
            DB::statement("ALTER TABLE sites MODIFY billing_status ENUM('free','active','exempt','server','past_due','restricted','suspended','cancelled','billing_required') NOT NULL DEFAULT 'free'");
        }

        DB::table('sites')
            ->where('hosting', 'dedicated')
            ->where('billing_status', 'free')
            ->update(['billing_status' => 'server', 'trial_ends_at' => null]);
    }

    public function down(): void
    {
        DB::table('sites')
            ->where('billing_status', 'server')
            ->update(['billing_status' => 'free']);

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement("ALTER TABLE sites MODIFY billing_status ENUM('free','active','exempt','past_due','restricted','suspended','cancelled','billing_required') NOT NULL DEFAULT 'free'");
        }
    }
};
