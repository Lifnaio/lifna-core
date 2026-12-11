<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('releases', function (Blueprint $table): void {
            $table->id();
            $table->ulid('uid')->unique();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->string('source_repository')->nullable();
            $table->string('source_commit', 64);
            $table->string('source_ref')->nullable();
            // Plain string + app-level validation, matching deployments.status.
            $table->string('status', 30)->default('building');
            $table->string('storage_disk', 50)->nullable();
            $table->string('artifact_path')->nullable();
            $table->unsignedBigInteger('artifact_size')->nullable();
            $table->string('artifact_digest', 71)->nullable();
            $table->string('signing_key_id', 64)->nullable();
            $table->json('runtime')->nullable();
            $table->json('validation')->nullable();
            $table->json('dependencies')->nullable();
            $table->json('provenance')->nullable();
            $table->text('failure_reason')->nullable();
            $table->timestamp('built_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('expired_at')->nullable();
            $table->timestamps();

            $table->index(['site_id', 'status']);
            $table->index(['site_id', 'source_commit']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('releases');
    }
};
