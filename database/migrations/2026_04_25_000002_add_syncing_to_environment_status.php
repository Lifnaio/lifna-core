<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE environments MODIFY status ENUM('pending','provisioning','active','deploying','syncing','failed','suspended','deleting','deleted') NOT NULL DEFAULT 'pending'");
    }

    public function down(): void
    {
        DB::statement("ALTER TABLE environments MODIFY status ENUM('pending','provisioning','active','deploying','failed','suspended','deleting','deleted') NOT NULL DEFAULT 'pending'");
    }
};
