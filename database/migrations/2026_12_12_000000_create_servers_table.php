<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('servers', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('slug', 64)->unique();
            $table->enum('pool', ['production', 'preview', 'build', 'shared', 'dedicated'])->default('shared');
            $table->enum('provider', ['local', 'manual', 'hetzner'])->default('manual');
            $table->enum('status', ['pending', 'active', 'degraded', 'offline', 'revoked'])->default('pending');
            $table->foreignId('agency_id')->nullable()->constrained()->nullOnDelete();
            $table->json('capabilities')->nullable();
            $table->json('capacity')->nullable();
            $table->text('pod_public_key')->nullable();
            $table->string('pod_version', 32)->nullable();
            $table->timestamp('last_heartbeat_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['pool', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('servers');
    }
};
