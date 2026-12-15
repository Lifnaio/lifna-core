<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('performance_hours', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('environment_id')->constrained()->cascadeOnDelete();
            $table->timestamp('hour');
            $table->unsignedInteger('requests')->default(0);
            $table->unsignedBigInteger('total_ms')->default(0);
            $table->unsignedInteger('max_ms')->default(0);
            $table->unsignedInteger('server_errors')->default(0);
            $table->unsignedInteger('max_memory_kb')->default(0);
            $table->json('histogram');
            $table->timestamps();

            $table->unique(['environment_id', 'hour']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('performance_hours');
    }
};
