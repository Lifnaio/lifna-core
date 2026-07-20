<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Per-site DB driver toggle (sqlite default, mariadb opt-in for paying tier).
     *
     * Architecture: one MariaDB sidecar per SITE (lifna-{slug}-db) with a separate
     * database+user per ENVIRONMENT inside it. SQLite is per-env-file as today.
     *
     * Site columns:
     *   db_driver           — 'sqlite' (default) or 'mariadb'
     *   db_root_password    — encrypted; root pwd for the per-site MariaDB sidecar
     *
     * Environment columns (only populated when site uses mariadb):
     *   db_name, db_user    — derived from env slug at provision time
     *   db_password         — encrypted, per-env
     */
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->string('db_driver', 20)->default('sqlite')->after('drupal_version');
            $table->text('db_root_password')->nullable()->after('db_driver');
        });
        Schema::table('environments', function (Blueprint $table): void {
            $table->string('db_name')->nullable()->after('database_name');
            $table->string('db_user')->nullable()->after('db_name');
            $table->text('db_password')->nullable()->after('db_user');
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->dropColumn(['db_driver', 'db_root_password']);
        });
        Schema::table('environments', function (Blueprint $table): void {
            $table->dropColumn(['db_name', 'db_user', 'db_password']);
        });
    }
};
