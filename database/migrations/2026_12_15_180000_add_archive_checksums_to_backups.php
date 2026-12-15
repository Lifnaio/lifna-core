<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('backups', function (Blueprint $table): void {
            // SHA-256 of each archive as stored offsite, so a Pod can check what it downloads.
            $table->json('archive_checksums')->nullable()->after('checksum');
        });
    }

    public function down(): void
    {
        Schema::table('backups', function (Blueprint $table): void {
            $table->dropColumn('archive_checksums');
        });
    }
};
