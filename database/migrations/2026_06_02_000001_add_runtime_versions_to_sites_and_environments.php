<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->string('solr_version')->default(config('lifna.solr.default_version', '9'))->after('solr_enabled');
        });

        Schema::table('environments', function (Blueprint $table): void {
            $table->string('solr_version')->default(config('lifna.solr.default_version', '9'))->after('php_version');
        });

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement("ALTER TABLE sites MODIFY php_version VARCHAR(255) NOT NULL DEFAULT '8.4'");
            DB::statement("ALTER TABLE environments MODIFY php_version VARCHAR(255) NOT NULL DEFAULT '8.4'");
        }
    }

    public function down(): void
    {
        Schema::table('environments', function (Blueprint $table): void {
            $table->dropColumn('solr_version');
        });

        Schema::table('sites', function (Blueprint $table): void {
            $table->dropColumn('solr_version');
        });

        if (DB::getDriverName() !== 'sqlite') {
            DB::statement("ALTER TABLE sites MODIFY php_version VARCHAR(255) NOT NULL DEFAULT '8.3'");
            DB::statement("ALTER TABLE environments MODIFY php_version VARCHAR(255) NOT NULL DEFAULT '8.3'");
        }
    }
};
