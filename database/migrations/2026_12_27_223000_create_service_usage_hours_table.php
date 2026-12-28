<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_usage_hours', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('server_id')->constrained()->cascadeOnDelete();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->foreignId('environment_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('service', 16);
            $table->string('container', 160);
            $table->timestamp('hour');
            $table->unsignedSmallInteger('samples');
            $table->decimal('cpu_total', 9, 2);
            $table->decimal('cpu_max', 5, 2);
            $table->decimal('cpu_last', 5, 2);
            $table->unsignedBigInteger('memory_total');
            $table->unsignedBigInteger('memory_max');
            $table->unsignedBigInteger('memory_last');
            $table->unsignedBigInteger('memory_limit');
            $table->timestamp('recorded_at')->nullable();

            $table->unique(['server_id', 'container', 'hour']);
            $table->index(['site_id', 'hour']);
            $table->index('hour');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_usage_hours');
    }
};
