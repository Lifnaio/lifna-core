<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('releases', function (Blueprint $table): void {
            $table->longText('build_log')->nullable()->after('failure_reason');
            $table->timestamp('build_started_at')->nullable()->after('build_log');
            $table->timestamp('build_finished_at')->nullable()->after('build_started_at');
            $table->timestamp('heartbeat_at')->nullable()->after('build_finished_at');
            $table->timestamp('cancel_requested_at')->nullable()->after('heartbeat_at');
            $table->index(['status', 'heartbeat_at']);
        });
    }

    public function down(): void
    {
        Schema::table('releases', function (Blueprint $table): void {
            $table->dropIndex(['status', 'heartbeat_at']);
            $table->dropColumn(['build_log', 'build_started_at', 'build_finished_at', 'heartbeat_at', 'cancel_requested_at']);
        });
    }
};
