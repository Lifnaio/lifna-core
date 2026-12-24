<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('server_transfers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->foreignId('from_workspace_id')->nullable()->constrained('workspaces')->nullOnDelete();
            $table->foreignId('to_workspace_id')->nullable()->constrained('workspaces')->nullOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('answered_by')->nullable()->constrained('users')->nullOnDelete();
            // Both are null when someone moves a server between workspaces of their own, which nobody has to accept.
            $table->string('recipient_email')->nullable();
            $table->char('token_hash', 64)->nullable()->unique();
            $table->string('status', 20);
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('answered_at')->nullable();
            $table->timestamps();
            $table->index(['server_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('server_transfers');
    }
};
