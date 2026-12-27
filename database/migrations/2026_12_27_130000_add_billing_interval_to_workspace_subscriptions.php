<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspace_subscriptions', function (Blueprint $table): void {
            $table->string('billing_interval', 10)->default('month')->after('price_pence');
            $table->string('next_billing_interval', 10)->nullable()->after('next_plan_key');
        });
    }

    public function down(): void
    {
        Schema::table('workspace_subscriptions', function (Blueprint $table): void {
            $table->dropColumn(['billing_interval', 'next_billing_interval']);
        });
    }
};
