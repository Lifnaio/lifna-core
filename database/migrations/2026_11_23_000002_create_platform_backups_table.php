<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('platform_backups', function (Blueprint $table): void {
            $table->id();
            $table->string('type')->default('control_plane');
            $table->enum('status', ['pending', 'running', 'complete', 'failed'])->default('pending');
            $table->string('retention_tier')->default('daily');
            $table->string('storage_disk')->nullable();
            $table->string('local_path')->nullable();
            $table->string('offsite_path')->nullable();
            $table->string('encryption_algorithm')->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->string('checksum', 64)->nullable();
            $table->string('integrity_checksum', 64)->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('restore_tested_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_backups');
    }
};
