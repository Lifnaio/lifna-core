<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('performance_routes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('environment_id')->constrained()->cascadeOnDelete();
            $table->timestamp('hour');
            $table->string('method', 8);
            $table->string('path', 255);
            $table->unsignedInteger('requests')->default(0);
            $table->unsignedBigInteger('total_ms')->default(0);
            $table->unsignedInteger('max_ms')->default(0);
            $table->unsignedInteger('server_errors')->default(0);
            $table->timestamps();

            $table->unique(['environment_id', 'hour', 'method', 'path']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('performance_routes');
    }
};
