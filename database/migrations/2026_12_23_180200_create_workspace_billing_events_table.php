<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workspace_billing_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('type', 60);
            $table->string('summary', 500);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // A Stripe event id, or a name for a notice that must go out once. Unique, so a repeat does nothing.
            $table->string('reference')->nullable()->unique();
            $table->timestamp('created_at')->nullable();

            $table->index(['workspace_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workspace_billing_events');
    }
};
