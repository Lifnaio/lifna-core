<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // SQLite ignores VARCHAR length caps — already unbounded TEXT.
        if (DB::getDriverName() === 'sqlite') {
            return;
        }
        // Sync/deploy errors can produce stack traces longer than VARCHAR(255).
        DB::statement('ALTER TABLE environments MODIFY health_message TEXT NULL');
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            return;
        }
        DB::statement('ALTER TABLE environments MODIFY health_message VARCHAR(255) NULL');
    }
};
