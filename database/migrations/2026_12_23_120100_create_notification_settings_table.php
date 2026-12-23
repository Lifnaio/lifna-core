<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notification_settings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            // Names this person's run of badge versions to their browsers without saying who they are.
            $table->char('stream', 26);
            $table->unsignedInteger('badge_count')->default(0);
            $table->unsignedBigInteger('badge_version')->default(0);
            $table->boolean('badge_enabled')->default(true);
            $table->boolean('show_names')->default(false);
            $table->json('muted_categories')->nullable();
            $table->json('muted_groups')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_settings');
    }
};
