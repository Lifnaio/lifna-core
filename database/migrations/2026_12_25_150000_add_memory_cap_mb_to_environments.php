<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('environments', function (Blueprint $table): void {
            // The raised cap its container has on its Pod; null means the standard LIFNA_POD_ENVIRONMENT_MEMORY.
            $table->unsignedInteger('memory_cap_mb')->nullable()->after('port');
        });
    }

    public function down(): void
    {
        Schema::table('environments', function (Blueprint $table): void {
            $table->dropColumn('memory_cap_mb');
        });
    }
};
