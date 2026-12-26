<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // uptime_monitored_since was first added by editing 2026_12_19_080000 after that migration had already run on
    // preview databases, so it gets its own guarded migration. The unused uptime_monitor_id/url columns left by the
    // earliest version are kept on purpose: no data is dropped.
    public function up(): void
    {
        if (! Schema::hasColumn('environments', 'uptime_monitored_since')) {
            Schema::table('environments', function (Blueprint $table): void {
                $table->timestamp('uptime_monitored_since')->nullable()->after('uptime_checked_at');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('environments', 'uptime_monitored_since')) {
            Schema::table('environments', function (Blueprint $table): void {
                $table->dropColumn('uptime_monitored_since');
            });
        }
    }
};
