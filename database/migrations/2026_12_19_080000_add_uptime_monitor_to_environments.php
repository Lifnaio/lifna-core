<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('environments', function (Blueprint $table): void {
            $table->string('uptime_monitor_id')->nullable()->after('health_message');
            $table->string('uptime_monitor_url')->nullable()->after('uptime_monitor_id');
            $table->string('uptime_status', 20)->nullable()->after('uptime_monitor_url');
            $table->timestamp('uptime_status_changed_at')->nullable()->after('uptime_status');
            $table->timestamp('uptime_checked_at')->nullable()->after('uptime_status_changed_at');
        });
    }

    public function down(): void
    {
        Schema::table('environments', function (Blueprint $table): void {
            $table->dropColumn(['uptime_monitor_id', 'uptime_monitor_url', 'uptime_status', 'uptime_status_changed_at', 'uptime_checked_at']);
        });
    }
};
