<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // This file was renamed from ..._add_uptime_monitor_to_environments after some preview databases had run it,
    // so each column is only added when it is missing.
    private const array COLUMNS = ['uptime_status', 'uptime_failures', 'uptime_status_changed_at', 'uptime_checked_at'];

    public function up(): void
    {
        Schema::table('environments', function (Blueprint $table): void {
            if (! Schema::hasColumn('environments', 'uptime_status')) {
                $table->string('uptime_status', 20)->nullable()->after('health_message');
            }
            if (! Schema::hasColumn('environments', 'uptime_failures')) {
                $table->unsignedTinyInteger('uptime_failures')->default(0)->after('uptime_status');
            }
            if (! Schema::hasColumn('environments', 'uptime_status_changed_at')) {
                $table->timestamp('uptime_status_changed_at')->nullable()->after('uptime_failures');
            }
            if (! Schema::hasColumn('environments', 'uptime_checked_at')) {
                $table->timestamp('uptime_checked_at')->nullable()->after('uptime_status_changed_at');
            }
        });
    }

    public function down(): void
    {
        $existing = array_values(array_filter(self::COLUMNS, fn (string $column): bool => Schema::hasColumn('environments', $column)));
        if ($existing !== []) {
            Schema::table('environments', function (Blueprint $table) use ($existing): void {
                $table->dropColumn($existing);
            });
        }
    }
};
