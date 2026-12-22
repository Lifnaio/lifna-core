<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('environment_worker_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('environment_worker_id')->constrained()->cascadeOnDelete();
            $table->enum('trigger', ['schedule', 'manual'])->default('schedule');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->enum('status', ['running', 'succeeded', 'failed', 'skipped'])->default('running');
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->text('output')->nullable();
            $table->timestamps();

            $table->index(['environment_worker_id', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('environment_worker_runs');
    }
};
