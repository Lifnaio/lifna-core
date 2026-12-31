<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_resources', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('database_mb');
            $table->unsignedInteger('cache_mb');
            $table->unsignedInteger('database_cpu_shares');
            $table->timestamp('applied_at');
            $table->unique(['site_id', 'server_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_resources');
    }
};
