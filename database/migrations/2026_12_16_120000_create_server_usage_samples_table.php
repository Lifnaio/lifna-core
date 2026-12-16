<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('server_usage_samples', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->timestamp('recorded_at');
            $table->unsignedSmallInteger('cpu_cores');
            $table->decimal('load_1m', 8, 2);
            $table->unsignedTinyInteger('cpu_percent');
            $table->unsignedTinyInteger('memory_percent');
            $table->unsignedTinyInteger('disk_percent');

            $table->index(['server_id', 'recorded_at']);
            $table->index('recorded_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('server_usage_samples');
    }
};
