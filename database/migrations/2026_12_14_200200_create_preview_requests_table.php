<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('preview_requests', function (Blueprint $table): void {
            $table->id();
            $table->string('public_id', 40)->unique();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->foreignId('environment_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('mcp_grant_id')->nullable()->constrained()->nullOnDelete();
            $table->string('branch', 100);
            $table->string('commit_sha', 40)->nullable();
            $table->unsignedInteger('pull_request_number')->nullable();
            $table->boolean('created_environment')->default(false);
            $table->timestamp('removed_at')->nullable();
            $table->timestamps();

            $table->index(['site_id', 'branch']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('preview_requests');
    }
};
