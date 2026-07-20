<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Solr index size is shown alongside DB+Files on the storage card so the
 * user has visibility into what their Solr addon is using on disk.
 * Deliberately stored separately and NOT counted against the storage quota
 * (Solr is a £8/mo addon; the index is part of what they're paying for).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('usage_records', function (Blueprint $table): void {
            $table->unsignedBigInteger('solr_size_bytes')->default(0)->after('files_size_bytes');
        });
    }

    public function down(): void
    {
        Schema::table('usage_records', function (Blueprint $table): void {
            $table->dropColumn('solr_size_bytes');
        });
    }
};
