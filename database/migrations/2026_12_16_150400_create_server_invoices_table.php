<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('server_invoices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('period_start');
            $table->date('period_end');
            $table->unsignedInteger('server_cost_pence');
            $table->unsignedInteger('management_fee_pence');
            $table->unsignedInteger('cover_pence');
            $table->unsignedInteger('subtotal_pence');
            $table->decimal('vat_percent', 5, 2);
            $table->unsignedInteger('vat_pence');
            $table->unsignedInteger('total_pence');
            $table->string('stripe_invoice_id')->nullable();
            $table->string('status', 20)->default('draft');
            $table->timestamps();

            $table->unique(['user_id', 'period_start']);
        });

        Schema::create('server_invoice_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('server_invoice_id')->constrained()->cascadeOnDelete();
            $table->foreignId('server_id')->nullable()->constrained()->nullOnDelete();
            $table->string('server_name');
            $table->string('server_type', 30)->nullable();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->unsignedTinyInteger('days_billed');
            $table->unsignedTinyInteger('days_in_month');
            $table->unsignedInteger('monthly_cost_minor');
            $table->char('cost_currency', 3);
            $table->decimal('exchange_rate', 12, 6);
            $table->date('exchange_rate_date')->nullable();
            $table->boolean('cost_passed_through')->default(true);
            $table->unsignedInteger('server_cost_pence');
            $table->decimal('management_percent', 5, 2);
            $table->unsignedInteger('management_minimum_pence');
            $table->unsignedInteger('management_fee_pence');
            $table->boolean('minimum_applied');
            $table->unsignedInteger('cover_partner_cost_pence')->nullable();
            $table->decimal('cover_margin_percent', 5, 2)->nullable();
            $table->unsignedInteger('cover_pence')->default(0);
            $table->unsignedInteger('total_pence');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('server_invoice_lines');
        Schema::dropIfExists('server_invoices');
    }
};
