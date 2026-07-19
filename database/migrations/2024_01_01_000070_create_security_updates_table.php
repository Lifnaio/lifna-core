<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('security_update_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->string('branch_name')->nullable(); // lifna-security-updates/YYYY-MM-DD-HHMM
            $table->foreignId('update_environment_id')->nullable()->constrained('environments')->nullOnDelete();
            $table->enum('status', [
                'pending', 'checking', 'packages_found', 'no_updates',
                'building', 'deploying', 'awaiting_approval',
                'approved', 'merging', 'merged', 'rejected', 'failed', 'cancelled',
            ])->default('pending');
            $table->text('log')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('security_update_packages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('security_update_run_id')->constrained()->cascadeOnDelete();
            $table->string('package_name');
            $table->string('current_version')->nullable();
            $table->string('new_version')->nullable();
            $table->enum('package_type', ['core', 'module', 'theme', 'library'])->default('module');
            $table->boolean('is_security_update')->default(true);
            $table->string('advisory_url')->nullable();
            $table->timestamps();
        });

        Schema::create('security_update_approvals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('security_update_run_id')->constrained()->cascadeOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->enum('decision', ['pending', 'approved', 'rejected'])->default('pending');
            $table->text('notes')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('security_update_approvals');
        Schema::dropIfExists('security_update_packages');
        Schema::dropIfExists('security_update_runs');
    }
};
