<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('backups', function (Blueprint $table): void {
            $table->string('retention_tier')->default('daily')->after('type');
            $table->enum('offsite_status', ['pending', 'complete', 'failed'])->default('pending')->after('storage_disk');
            $table->json('offsite_paths')->nullable()->after('private_files_path');
            $table->string('integrity_checksum', 64)->nullable()->after('checksum');
            $table->timestamp('verified_at')->nullable()->after('deleted_at_storage');
            $table->timestamp('restore_tested_at')->nullable()->after('verified_at');
        });
    }

    public function down(): void
    {
        Schema::table('backups', function (Blueprint $table): void {
            $table->dropColumn(['retention_tier', 'offsite_status', 'offsite_paths', 'integrity_checksum', 'verified_at', 'restore_tested_at']);
        });
    }
};
