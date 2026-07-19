<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            if (Schema::hasColumn('sites', 'solr_version')) {
                $table->dropColumn('solr_version');
            }
            if (Schema::hasColumn('sites', 'solr_addon_active')) {
                $table->dropColumn('solr_addon_active');
            }
            if (Schema::hasColumn('sites', 'solr_enabled')) {
                $table->dropColumn('solr_enabled');
            }
        });

        Schema::table('environments', function (Blueprint $table): void {
            if (Schema::hasColumn('environments', 'solr_version')) {
                $table->dropColumn('solr_version');
            }
        });

        Schema::table('usage_records', function (Blueprint $table): void {
            if (Schema::hasColumn('usage_records', 'solr_size_bytes')) {
                $table->dropColumn('solr_size_bytes');
            }
        });

        Schema::table('usage_snapshots', function (Blueprint $table): void {
            if (Schema::hasColumn('usage_snapshots', 'solr_size_bytes')) {
                $table->dropColumn('solr_size_bytes');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('sites', 'solr_enabled')) {
            Schema::table('sites', function (Blueprint $table): void {
                $table->boolean('solr_enabled')->default(false)->after('redis_enabled');
            });
        }

        if (! Schema::hasColumn('sites', 'solr_version')) {
            Schema::table('sites', function (Blueprint $table): void {
                $table->string('solr_version')->default('9')->after('solr_enabled');
            });
        }

        if (! Schema::hasColumn('sites', 'solr_addon_active')) {
            Schema::table('sites', function (Blueprint $table): void {
                $table->boolean('solr_addon_active')->default(false)->after('solr_version');
            });
        }

        if (! Schema::hasColumn('environments', 'solr_version')) {
            Schema::table('environments', function (Blueprint $table): void {
                $table->string('solr_version')->default('9')->after('php_version');
            });
        }

        if (! Schema::hasColumn('usage_records', 'solr_size_bytes')) {
            Schema::table('usage_records', function (Blueprint $table): void {
                $table->unsignedBigInteger('solr_size_bytes')->default(0)->after('files_size_bytes');
            });
        }

        if (! Schema::hasColumn('usage_snapshots', 'solr_size_bytes')) {
            Schema::table('usage_snapshots', function (Blueprint $table): void {
                $table->unsignedBigInteger('solr_size_bytes')->default(0)->after('files_size_bytes');
            });
        }
    }
};
