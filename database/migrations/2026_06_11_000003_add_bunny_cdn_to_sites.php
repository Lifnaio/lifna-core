<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->boolean('bunny_cdn_enabled')->default(false)->after('access_allowed_ips');
            $table->unsignedBigInteger('bunny_pull_zone_id')->nullable()->after('bunny_cdn_enabled');
            $table->string('bunny_pull_zone_name')->nullable()->after('bunny_pull_zone_id');
            $table->string('bunny_cdn_hostname')->nullable()->after('bunny_pull_zone_name');
            $table->timestamp('bunny_last_synced_at')->nullable()->after('bunny_cdn_hostname');
            $table->string('bunny_last_error', 500)->nullable()->after('bunny_last_synced_at');
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->dropColumn([
                'bunny_cdn_enabled',
                'bunny_pull_zone_id',
                'bunny_pull_zone_name',
                'bunny_cdn_hostname',
                'bunny_last_synced_at',
                'bunny_last_error',
            ]);
        });
    }
};
