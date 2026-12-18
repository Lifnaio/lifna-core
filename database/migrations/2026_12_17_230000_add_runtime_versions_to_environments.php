<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('environments', function (Blueprint $table): void {
            $table->json('runtime_versions')->nullable();
            $table->timestamp('runtime_versions_checked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('environments', function (Blueprint $table): void {
            $table->dropColumn(['runtime_versions', 'runtime_versions_checked_at']);
        });
    }
};
