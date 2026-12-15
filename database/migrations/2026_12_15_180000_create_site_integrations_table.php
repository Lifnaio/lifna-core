<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_integrations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->string('provider', 32);
            $table->boolean('enabled')->default(true);
            $table->json('settings')->nullable();
            $table->text('secret')->nullable();
            $table->timestamp('last_tested_at')->nullable();
            $table->boolean('last_test_ok')->nullable();
            $table->string('last_test_message', 500)->nullable();
            $table->timestamps();

            $table->unique(['site_id', 'provider']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_integrations');
    }
};
