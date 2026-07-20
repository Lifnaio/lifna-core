<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('billing_exempt')->default(false)->after('blocked_at');
        });

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement("ALTER TABLE sites MODIFY billing_status ENUM('free','active','exempt','past_due','restricted','suspended','cancelled','billing_required') NOT NULL DEFAULT 'free'");
        }
    }

    public function down(): void
    {
        DB::table('sites')
            ->where('billing_status', 'exempt')
            ->update(['billing_status' => 'free']);

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement("ALTER TABLE sites MODIFY billing_status ENUM('free','active','past_due','restricted','suspended','cancelled','billing_required') NOT NULL DEFAULT 'free'");
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('billing_exempt');
        });
    }
};
