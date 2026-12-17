<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_deals', function (Blueprint $table): void {
            $table->id();
            $table->morphs('dealable');
            $table->string('kind', 20);
            $table->decimal('percent_off', 5, 2)->nullable();
            $table->unsignedInteger('amount_off_pence')->nullable();
            $table->string('reason', 500);
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('ends_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->foreignId('ended_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['ended_at', 'ends_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_deals');
    }
};
