<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('backups', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->foreignId('environment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->enum('type', ['manual', 'automated', 'pre_deploy', 'pre_sync'])->default('automated');
            $table->enum('status', ['pending', 'running', 'complete', 'failed', 'deleted'])->default('pending');
            $table->string('storage_disk')->default('local');
            $table->string('db_path')->nullable();
            $table->string('files_path')->nullable();
            $table->string('private_files_path')->nullable();
            $table->bigInteger('size_bytes')->nullable();
            $table->string('checksum')->nullable();
            $table->string('notes')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('deleted_at_storage')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('backups');
    }
};
