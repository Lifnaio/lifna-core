<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_access_grants', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->foreignId('granted_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('note', 500)->nullable();
            $table->dateTime('expires_at');
            $table->dateTime('ended_at')->nullable();
            $table->foreignId('ended_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['site_id', 'ended_at', 'expires_at']);
        });

        Schema::create('support_access_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('support_access_grant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('description', 255);
            $table->boolean('is_change')->default(false);
            // Reopening the same page within a few minutes counts up here instead of filling the log.
            $table->unsignedInteger('times')->default(1);
            $table->timestamps();
            $table->index(['site_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_access_events');
        Schema::dropIfExists('support_access_grants');
    }
};
