<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->unsignedInteger('monthly_cost_minor')->nullable()->after('monthly_price_pence');
            $table->char('cost_currency', 3)->default('EUR')->after('monthly_cost_minor');
            $table->boolean('cover_enabled')->default(false)->after('cost_currency');
            $table->unsignedInteger('cover_partner_cost_pence')->nullable()->after('cover_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->dropColumn(['monthly_cost_minor', 'cost_currency', 'cover_enabled', 'cover_partner_cost_pence']);
        });
    }
};
