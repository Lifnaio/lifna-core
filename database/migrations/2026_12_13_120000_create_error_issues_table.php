<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('error_issues', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('environment_id')->constrained()->cascadeOnDelete();
            $table->char('fingerprint', 64);
            $table->string('type');
            $table->text('message');
            $table->string('file', 1024)->nullable();
            $table->unsignedInteger('line')->nullable();
            $table->string('status', 16)->default('open');
            $table->unsignedBigInteger('occurrences')->default(0);
            $table->string('first_seen_commit', 64)->nullable();
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->timestamp('resolved_at')->nullable();
            $table->timestamp('notified_at')->nullable();
            $table->json('latest_event');
            $table->timestamps();

            $table->unique(['environment_id', 'fingerprint']);
            $table->index(['environment_id', 'status', 'last_seen_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('error_issues');
    }
};
