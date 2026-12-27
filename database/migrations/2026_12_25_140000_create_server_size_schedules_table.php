<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('server_size_schedules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('to_server_type', 30);
            // The size it goes back to: what the server was when it went up, not when the times were set.
            $table->string('from_server_type', 30);
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->string('timezone', 64)->default('UTC');
            $table->unsignedInteger('extra_pence')->default(0);
            $table->string('status', 20)->default('scheduled');
            $table->string('note', 500)->nullable();
            $table->dateTime('warned_at')->nullable();
            $table->dateTime('delay_notified_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'starts_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('server_size_schedules');
    }
};
