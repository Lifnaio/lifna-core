<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Optional services + email config. All written into web/sites/default/lifna.settings.php
     * by SiteSettingsGenerator on container start; the runner image's settings.php
     * includes that file at the end.
     *
     * Pricing model: Redis is included free (lightweight), Solr is a paid addon
     * (heavier — own JVM container).
     */
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->boolean('redis_enabled')->default(false)->after('drupal_package');
            $table->boolean('solr_enabled')->default(false)->after('redis_enabled');
            $table->boolean('solr_addon_active')->default(false)->after('solr_enabled');

            // Email — defaults to platform-managed SMTP relay.
            $table->boolean('email_use_platform_relay')->default(true)->after('solr_addon_active');
            $table->string('smtp_host')->nullable()->after('email_use_platform_relay');
            $table->unsignedSmallInteger('smtp_port')->nullable()->after('smtp_host');
            $table->string('smtp_username')->nullable()->after('smtp_port');
            $table->text('smtp_password')->nullable()->after('smtp_username');                 // encrypted
            $table->string('smtp_encryption', 10)->nullable()->after('smtp_password');         // tls|ssl|null
            $table->string('smtp_from_address')->nullable()->after('smtp_encryption');
            $table->string('smtp_from_name')->nullable()->after('smtp_from_address');
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->dropColumn([
                'redis_enabled', 'solr_enabled', 'solr_addon_active',
                'email_use_platform_relay', 'smtp_host', 'smtp_port',
                'smtp_username', 'smtp_password', 'smtp_encryption',
                'smtp_from_address', 'smtp_from_name',
            ]);
        });
    }
};
