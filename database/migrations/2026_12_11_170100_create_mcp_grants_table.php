<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mcp_grants', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('mcp_client_id')->constrained()->cascadeOnDelete();
            $table->json('scopes');
            // Null means every site the user owns or manages through an agency, evaluated per call.
            $table->json('site_ids')->nullable();
            $table->boolean('allow_production')->default(false);
            $table->string('code_hash', 64)->nullable()->unique();
            $table->string('code_challenge', 128)->nullable();
            $table->string('redirect_uri', 2048)->nullable();
            $table->timestamp('code_expires_at')->nullable();
            $table->string('access_token_hash', 64)->nullable()->unique();
            $table->timestamp('access_expires_at')->nullable();
            $table->string('refresh_token_hash', 64)->nullable()->unique();
            $table->string('previous_refresh_token_hash', 64)->nullable()->index();
            $table->timestamp('refresh_expires_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_grants');
    }
};
