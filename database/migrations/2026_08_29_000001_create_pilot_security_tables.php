<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->boolean('pilot_security_updates_enabled')->default(true)->after('auto_security_updates');
        });

        Schema::create('security_audits', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->string('commit_sha', 64)->nullable();
            $table->string('status', 30)->default('running');
            $table->json('result')->nullable();
            $table->text('failure')->nullable();
            $table->timestamp('started_at');
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->index(['site_id', 'started_at']);
        });

        Schema::create('security_findings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->foreignId('security_audit_id')->constrained()->cascadeOnDelete();
            $table->string('package');
            $table->string('advisory_id');
            $table->string('title')->nullable();
            $table->string('affected_versions')->nullable();
            $table->string('cve')->nullable();
            $table->string('severity', 30)->nullable();
            $table->string('installed_version')->default('');
            $table->string('fixed_version')->nullable();
            $table->text('advisory_url')->nullable();
            $table->string('status', 30)->default('actionable');
            $table->timestamp('detected_at');
            $table->timestamps();
            $table->unique(['site_id', 'package', 'advisory_id', 'installed_version'], 'security_findings_identity');
        });

        Schema::create('pilot_tasks', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->string('type', 40);
            $table->foreignId('security_finding_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('state', 40)->default('detected');
            $table->string('provider', 40)->nullable();
            $table->string('repository')->nullable();
            $table->string('branch')->nullable();
            $table->string('commit_sha', 64)->nullable();
            $table->foreignId('environment_id')->nullable()->constrained('environments')->nullOnDelete();
            $table->string('pull_request_number')->nullable();
            $table->text('pull_request_url')->nullable();
            $table->string('ci_status', 30)->nullable();
            $table->unsignedTinyInteger('repair_attempts')->default(0);
            $table->timestamp('notified_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
            $table->unique(['type', 'security_finding_id']);
        });

        Schema::create('pilot_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->foreignId('pilot_task_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('type', 80);
            $table->string('status', 30)->nullable();
            $table->string('message');
            $table->json('metadata')->nullable();
            $table->timestamps();
            $table->index(['site_id', 'created_at']);
        });

        Schema::create('pilot_validation_results', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('pilot_task_id')->constrained()->cascadeOnDelete();
            $table->string('type', 80);
            $table->string('name')->nullable();
            $table->string('status', 30);
            $table->boolean('required')->default(true);
            $table->text('output')->nullable();
            $table->text('reference_url')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
            $table->unique(['pilot_task_id', 'type', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pilot_validation_results');
        Schema::dropIfExists('pilot_events');
        Schema::dropIfExists('pilot_tasks');
        Schema::dropIfExists('security_findings');
        Schema::dropIfExists('security_audits');
        Schema::table('sites', fn (Blueprint $table) => $table->dropColumn('pilot_security_updates_enabled'));
    }
};
