<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('data_transfers', function (Blueprint $table): void {
            $table->id();
            $table->ulid()->unique();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->foreignId('environment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('action_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('backup_id')->nullable()->constrained()->nullOnDelete();
            $table->string('direction', 10);
            $table->string('status', 20);
            // Which queued step of a push may run next, so a job the queue hands out twice runs once.
            $table->string('stage', 20)->nullable();
            $table->string('disk', 50);
            $table->json('archives');
            $table->boolean('scrubbed')->default(false);
            $table->text('error')->nullable();
            $table->dateTime('expires_at');
            $table->dateTime('archives_deleted_at')->nullable();
            $table->timestamps();
            $table->index(['environment_id', 'status']);
            $table->index(['archives_deleted_at', 'expires_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('data_transfers');
    }
};
