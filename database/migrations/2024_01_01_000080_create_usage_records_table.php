<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('usage_records', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->foreignId('environment_id')->nullable()->constrained()->nullOnDelete();
            $table->string('period'); // YYYY-MM
            $table->bigInteger('visits')->default(0);
            $table->bigInteger('db_size_bytes')->default(0);
            $table->bigInteger('files_size_bytes')->default(0);
            $table->bigInteger('bandwidth_bytes')->default(0);
            $table->boolean('visits_warning')->default(false);
            $table->boolean('db_warning')->default(false);
            $table->boolean('files_warning')->default(false);
            $table->boolean('bandwidth_warning')->default(false);
            $table->boolean('over_limit')->default(false);
            $table->timestamp('recorded_at')->nullable();
            $table->timestamps();

            $table->unique(['site_id', 'period']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('usage_records');
    }
};
