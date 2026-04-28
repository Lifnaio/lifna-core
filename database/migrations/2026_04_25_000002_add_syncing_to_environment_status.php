<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // SQLite stores enums as TEXT — no enforcement, no need to widen.
        if (DB::getDriverName() === 'sqlite') {
            return;
        }
        DB::statement("ALTER TABLE environments MODIFY status ENUM('pending','provisioning','active','deploying','syncing','failed','suspended','deleting','deleted') NOT NULL DEFAULT 'pending'");
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }
        DB::statement("ALTER TABLE environments MODIFY status ENUM('pending','provisioning','active','deploying','failed','suspended','deleting','deleted') NOT NULL DEFAULT 'pending'");
    }
};
