<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->timestamp('ordered_at')->nullable()->after('provider_server_type');
            $table->unsignedInteger('monthly_price_pence')->nullable()->after('ordered_at');
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->dropColumn(['ordered_at', 'monthly_price_pence']);
        });
    }
};
