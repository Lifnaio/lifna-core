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
            // The day of the first payment at the full price; null when the customer never had the launch price.
            $table->timestamp('launch_ends_at')->nullable()->after('stripe_coupon_id');
        });
    }

    public function down(): void
    {
        Schema::table('workspace_subscriptions', function (Blueprint $table): void {
            $table->dropColumn('launch_ends_at');
        });
    }
};
