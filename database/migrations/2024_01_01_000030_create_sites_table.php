<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sites', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('agency_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->string('slug')->unique();
            $table->enum('type', ['new', 'github', 'gitlab'])->default('new');
            $table->string('git_repo_path')->nullable();
            $table->string('git_remote_url')->nullable();
            $table->string('git_provider')->nullable(); // github, gitlab
            $table->string('git_token', 500)->nullable(); // encrypted
            $table->string('git_default_branch')->default('main');
            $table->string('git_develop_branch')->default('develop');
            $table->enum('status', [
                'provisioning', 'active', 'suspended', 'billing_required',
                'deleting', 'deleted', 'failed',
            ])->default('provisioning');
            $table->string('custom_domain')->nullable()->unique();
            $table->boolean('custom_domain_verified')->default(false);
            // String, not enum — extended by a later migration with grace states.
            $table->string('billing_status', 30)->default('free');
            $table->string('stripe_subscription_id')->nullable();
            $table->timestamp('billing_started_at')->nullable();
            $table->timestamp('trial_ends_at')->nullable();
            $table->boolean('auto_security_updates')->default(true);
            $table->boolean('auto_deploy_updates')->default(false);
            $table->string('php_version')->default('8.3');
            $table->string('drupal_version')->nullable();
            $table->integer('preview_env_count')->default(0);
            $table->timestamp('last_deploy_at')->nullable();
            $table->timestamp('last_backup_at')->nullable();
            $table->string('provision_log')->nullable();
            $table->json('agency_markup')->nullable(); // {price_pence, markup_pence}
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('build_commands', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('command', 1000);
            $table->integer('order')->default(0);
            $table->boolean('enabled')->default(true);
            $table->json('environments')->nullable(); // ['main', 'develop', 'preview']
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('build_commands');
        Schema::dropIfExists('sites');
    }
};
