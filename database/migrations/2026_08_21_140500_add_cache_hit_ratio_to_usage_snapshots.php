<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('usage_snapshots', function (Blueprint $table): void {
            $table->decimal('cache_hit_ratio', 5, 2)->nullable()->after('bandwidth_bytes');
        });
    }

    public function down(): void
    {
        Schema::table('usage_snapshots', function (Blueprint $table): void {
            $table->dropColumn('cache_hit_ratio');
        });
    }
};
