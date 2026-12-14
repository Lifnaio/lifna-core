<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('error_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('error_issue_id')->constrained()->cascadeOnDelete();
            $table->char('user_hash', 64)->nullable();
            $table->string('method', 16)->nullable();
            $table->string('path', 1024)->nullable();
            $table->string('commit', 64)->nullable();
            $table->timestamp('created_at')->index();

            $table->index(['error_issue_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('error_events');
    }
};
