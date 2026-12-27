<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('workspace_trials', function (Blueprint $table): void {
            $table->id();
            // Kept after an account is deleted, as a hash only, so signing up again doesn't start another trial.
            $table->string('email_hash', 64)->unique();
            $table->foreignId('workspace_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('workspace_trials');
    }
};
