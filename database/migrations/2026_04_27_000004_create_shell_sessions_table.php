<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shell_sessions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('environment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Action that owns this session in the activity feed.
            $table->foreignId('action_id')->nullable()->constrained()->nullOnDelete();
            // jti from the HMAC token — used by the broker for one-time-use enforcement.
            $table->string('jti', 64)->unique();
            $table->timestamp('issued_at');
            $table->timestamp('connected_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->unsignedInteger('duration_seconds')->nullable();
            // 'user_quit' | 'idle_timeout' | 'broker_killed' | 'container_died' | 'token_expired_unused'
            $table->string('close_reason', 40)->nullable();
            // Bash history dump from the session, AFTER LogRedactor has scrubbed secrets.
            $table->longText('history_redacted')->nullable();
            $table->timestamps();
            $table->index(['environment_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shell_sessions');
    }
};
