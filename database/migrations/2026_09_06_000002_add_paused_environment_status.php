<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE environments MODIFY status ENUM('pending','provisioning','active','deploying','syncing','draft','paused','pausing','failed','suspended','deleting','deleted') NOT NULL DEFAULT 'pending'");
        }
    }

    public function down(): void
    {
        DB::table('environments')->whereIn('status', ['paused', 'pausing'])->update(['status' => 'suspended']);
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE environments MODIFY status ENUM('pending','provisioning','active','deploying','syncing','draft','failed','suspended','deleting','deleted') NOT NULL DEFAULT 'pending'");
        }
    }
};
