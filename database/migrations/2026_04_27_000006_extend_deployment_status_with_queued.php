<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Manual-deploy envs accumulate 'queued' deployment rows on each push.
     * The user picks them up by clicking Deploy on the env page.
     */
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }
        DB::statement("ALTER TABLE deployments MODIFY status ENUM('queued','pending','running','success','failed','cancelled') NOT NULL DEFAULT 'pending'");
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }
        DB::statement("ALTER TABLE deployments MODIFY status ENUM('pending','running','success','failed','cancelled') NOT NULL DEFAULT 'pending'");
    }
};
