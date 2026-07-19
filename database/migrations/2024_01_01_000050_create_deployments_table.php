<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deployments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->foreignId('environment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('triggered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('branch');
            $table->string('commit_hash')->nullable();
            $table->string('commit_message')->nullable();
            // Plain string + app-level validation — enum() emits a CHECK on SQLite that
            // can't be widened by later "extend" migrations (e.g. adding 'queued').
            $table->string('status', 30)->default('pending');
            $table->string('trigger', 30)->default('manual');
            $table->text('log')->nullable(); // deployment output (no secrets)
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->integer('duration_seconds')->nullable();
            $table->string('pre_deploy_backup_id')->nullable();
            $table->json('steps')->nullable(); // step results
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deployments');
    }
};
