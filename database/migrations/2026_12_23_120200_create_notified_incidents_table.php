<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notified_incidents', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('incident_key', 100);
            $table->timestamp('first_seen_at');
            $table->timestamp('notified_at')->nullable();
            $table->timestamp('resolved_at')->nullable();

            $table->unique(['user_id', 'incident_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notified_incidents');
    }
};
