<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('environments', function (Blueprint $table): void {
            // Which environment this one was branched from (main, develop, etc.)
            $table->foreignId('source_environment_id')->nullable()->after('site_id')
                ->constrained('environments')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('environments', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('source_environment_id');
        });
    }
};
