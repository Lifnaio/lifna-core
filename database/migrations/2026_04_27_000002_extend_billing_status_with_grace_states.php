<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // billing_status was an enum; extend it to capture the grace ladder.
        // SQLite stores enums as TEXT — no enforcement, no need to widen.
        if (DB::getDriverName() !== 'sqlite') {
            DB::statement("ALTER TABLE sites MODIFY billing_status ENUM('free','active','past_due','restricted','suspended','cancelled','billing_required') NOT NULL DEFAULT 'free'");
        }

        Schema::table('sites', function (Blueprint $table): void {
            $table->timestamp('payment_failed_at')->nullable()->after('billing_started_at');
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->dropColumn('payment_failed_at');
        });
        if (DB::getDriverName() !== 'sqlite') {
            DB::statement("ALTER TABLE sites MODIFY billing_status ENUM('free','active','suspended','cancelled','billing_required') NOT NULL DEFAULT 'free'");
        }
    }
};
