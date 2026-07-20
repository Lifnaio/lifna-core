<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Storage upsell: each site gets a base allowance (config) and can buy extra
     * 10 GB blocks. Number of blocks here drives a Stripe metered subscription item.
     */
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->unsignedSmallInteger('storage_addon_blocks')->default(0)->after('preview_env_count');
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->dropColumn('storage_addon_blocks');
        });
    }
};
