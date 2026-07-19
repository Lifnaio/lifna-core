<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Per-branch custom domains. Production envs continue to read from sites.custom_domain
     * (it's tied to billing). Non-prod envs (preview/develop) can attach their own domain
     * here, e.g. staging.example.com → develop env.
     */
    public function up(): void
    {
        Schema::table('environments', function (Blueprint $table): void {
            $table->string('custom_domain')->nullable()->after('url');
            $table->boolean('custom_domain_verified')->default(false)->after('custom_domain');
            $table->enum('domain_status', ['none', 'pending', 'verified', 'failed'])->default('none')->after('custom_domain_verified');
            $table->enum('ssl_status', ['none', 'pending', 'active', 'failed'])->default('none')->after('domain_status');
            $table->timestamp('domain_last_checked_at')->nullable()->after('ssl_status');
            $table->string('domain_check_error', 500)->nullable()->after('domain_last_checked_at');
        });
    }

    public function down(): void
    {
        Schema::table('environments', function (Blueprint $table): void {
            $table->dropColumn([
                'custom_domain', 'custom_domain_verified', 'domain_status',
                'ssl_status', 'domain_last_checked_at', 'domain_check_error',
            ]);
        });
    }
};
