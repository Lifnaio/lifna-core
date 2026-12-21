<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('environments', function (Blueprint $table): void {
            $table->string('uptime_status', 20)->nullable()->after('health_message');
            $table->unsignedTinyInteger('uptime_failures')->default(0)->after('uptime_status');
            $table->timestamp('uptime_status_changed_at')->nullable()->after('uptime_failures');
            $table->timestamp('uptime_checked_at')->nullable()->after('uptime_status_changed_at');
            $table->timestamp('uptime_monitored_since')->nullable()->after('uptime_checked_at');
        });
    }

    public function down(): void
    {
        Schema::table('environments', function (Blueprint $table): void {
            $table->dropColumn(['uptime_status', 'uptime_failures', 'uptime_status_changed_at', 'uptime_checked_at', 'uptime_monitored_since']);
        });
    }
};
