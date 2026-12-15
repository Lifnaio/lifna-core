<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('environment_workers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('environment_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->enum('type', ['queue', 'custom', 'schedule']);
            $table->json('queues')->nullable();
            $table->string('command', 1000)->nullable();
            $table->string('schedule', 100)->nullable();
            $table->unsignedInteger('time_limit')->default(60);
            $table->unsignedInteger('sleep')->default(10);
            $table->unsignedTinyInteger('processes')->default(1);
            $table->boolean('enabled')->default(true);
            $table->timestamp('last_run_at')->nullable();
            $table->boolean('last_run_ok')->nullable();
            $table->text('last_run_output')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('environment_workers');
    }
};
