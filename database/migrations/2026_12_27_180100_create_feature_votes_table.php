<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('feature_votes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // A GitHub issue number. The issues themselves are only cached, never stored.
            $table->unsignedInteger('issue_number')->index();
            $table->timestamps();
            $table->unique(['user_id', 'issue_number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('feature_votes');
    }
};
