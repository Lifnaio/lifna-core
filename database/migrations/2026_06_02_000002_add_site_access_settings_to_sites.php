<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->boolean('email_sending_enabled')->default(true)->after('email_use_platform_relay');
            $table->boolean('hide_from_search_engines')->default(false)->after('smtp_from_name');
            $table->json('access_allowed_ips')->nullable()->after('hide_from_search_engines');
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->dropColumn([
                'email_sending_enabled',
                'hide_from_search_engines',
                'access_allowed_ips',
            ]);
        });
    }
};
