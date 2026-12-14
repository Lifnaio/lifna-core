<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->string('provider_server_id', 64)->nullable()->after('provider');
            $table->string('provider_location', 32)->nullable()->after('provider_server_id');
            $table->string('provider_server_type', 32)->nullable()->after('provider_location');
            $table->string('public_ipv4', 45)->nullable()->after('provider_server_type');
            $table->string('public_ipv6', 64)->nullable()->after('public_ipv4');
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->dropColumn(['provider_server_id', 'provider_location', 'provider_server_type', 'public_ipv4', 'public_ipv6']);
        });
    }
};
