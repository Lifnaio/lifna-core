<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_deals', function (Blueprint $table): void {
            $table->unsignedInteger('price_pence')->nullable()->after('amount_off_pence');
        });
    }

    public function down(): void
    {
        Schema::table('billing_deals', function (Blueprint $table): void {
            $table->dropColumn('price_pence');
        });
    }
};
