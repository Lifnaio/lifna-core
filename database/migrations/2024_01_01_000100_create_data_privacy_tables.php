<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deletion_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->morphs('deletable'); // can be User, Site, Environment, etc.
            $table->enum('type', ['account', 'site', 'environment', 'data_only'])->default('account');
            $table->enum('status', ['pending', 'processing', 'completed', 'failed', 'cancelled'])->default('pending');
            $table->text('reason')->nullable();
            $table->timestamp('scheduled_for')->nullable(); // after retention period
            $table->timestamp('processed_at')->nullable();
            $table->text('processing_log')->nullable();
            $table->timestamps();
        });

        Schema::create('data_export_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('site_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('environment_id')->nullable()->constrained()->nullOnDelete();
            // String — type extended by a later migration ('site_code'). Status enum is fine.
            $table->string('type', 30)->default('site_db');
            $table->enum('status', ['pending', 'processing', 'ready', 'expired', 'failed'])->default('pending');
            $table->string('download_token')->unique()->nullable();
            $table->string('file_path')->nullable();
            $table->bigInteger('file_size')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('downloaded_at')->nullable();
            $table->text('gdpr_warning_shown')->nullable(); // record consent to download PII
            $table->timestamps();
        });

        Schema::create('consent_records', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type'); // terms, privacy, dpa, marketing, data_sync_warning
            $table->string('version')->default('1.0');
            $table->boolean('accepted')->default(true);
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('consent_records');
        Schema::dropIfExists('data_export_requests');
        Schema::dropIfExists('deletion_requests');
    }
};
