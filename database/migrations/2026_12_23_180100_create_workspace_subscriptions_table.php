<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workspace_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('plan_key', 40);
            // What was sold, so a later change to the plan never changes what this customer pays or may use.
            $table->unsignedInteger('price_pence');
            $table->string('currency', 3);
            $table->unsignedInteger('servers');
            $table->string('status', 30);
            $table->string('stripe_subscription_id')->nullable()->unique();
            $table->string('stripe_price_id')->nullable();
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamp('current_period_ends_at')->nullable();
            $table->timestamp('cancels_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamp('past_due_since')->nullable();
            $table->string('next_plan_key', 40)->nullable();
            $table->timestamp('next_plan_at')->nullable();
            $table->timestamps();

            $table->index(['workspace_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workspace_subscriptions');
    }
};
