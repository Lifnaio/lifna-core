<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('server_billing_periods', function (Blueprint $table): void {
            $table->id();
            // Kept when the server is deleted, so the month it was deleted in can still be invoiced.
            $table->foreignId('server_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('server_name');
            $table->timestamp('starts_at');
            $table->timestamp('ends_at')->nullable();
            $table->unsignedInteger('monthly_cost_minor');
            $table->char('cost_currency', 3);
            $table->string('server_type', 30)->nullable();
            $table->boolean('cost_passed_through')->default(true);
            $table->boolean('cover_enabled')->default(false);
            $table->unsignedInteger('cover_partner_cost_pence')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'starts_at']);
            $table->index(['server_id', 'ends_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('server_billing_periods');
    }
};
