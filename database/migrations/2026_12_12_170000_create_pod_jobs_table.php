<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pod_jobs', function (Blueprint $table): void {
            $table->id();
            $table->ulid('job_id')->unique();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->foreignId('environment_id')->nullable()->constrained()->nullOnDelete();
            $table->string('operation', 64);
            $table->unsignedSmallInteger('operation_version')->default(1);
            $table->text('params');
            $table->string('idempotency_key', 128);
            $table->boolean('idempotent')->default(true);
            $table->enum('status', ['queued', 'leased', 'running', 'succeeded', 'failed', 'cancelled', 'timed_out', 'lost'])->default('queued');
            $table->unsignedSmallInteger('attempt')->default(0);
            $table->unsignedSmallInteger('max_attempts')->default(3);
            $table->unsignedInteger('timeout_seconds')->default(600);
            $table->unsignedTinyInteger('progress')->default(0);
            $table->string('step')->nullable();
            $table->unsignedInteger('last_sequence')->default(0);
            $table->longText('log')->nullable();
            $table->json('result')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('lease_expires_at')->nullable();
            $table->timestamp('cancel_requested_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->unique(['server_id', 'idempotency_key']);
            $table->index(['server_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pod_jobs');
    }
};
