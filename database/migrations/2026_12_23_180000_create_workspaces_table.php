<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workspaces', function (Blueprint $table): void {
            $table->id();
            // One or the other: a personal workspace belongs to a person, a team workspace to a team.
            $table->foreignId('user_id')->nullable()->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('team_id')->nullable()->unique()->constrained()->cascadeOnDelete();
            // Never the person's own Stripe customer, which carries their older per-site subscription.
            $table->string('stripe_id')->nullable()->unique();
            $table->string('pm_type')->nullable();
            $table->string('pm_last_four', 4)->nullable();
            $table->unsignedInteger('approved_servers')->nullable();
            $table->string('approved_stripe_price_id')->nullable();
            $table->unsignedInteger('approved_price_pence')->nullable();
            $table->string('approval_reason', 500)->nullable();
            $table->foreignId('approved_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workspaces');
    }
};
