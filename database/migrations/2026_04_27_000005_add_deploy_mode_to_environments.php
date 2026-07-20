<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('environments', function (Blueprint $table): void {
            // 'auto'   — every push triggers a deploy (default for develop + preview)
            // 'manual' — pushes accumulate as 'queued' deployments; user clicks Deploy (default for production)
            $table->enum('deploy_mode', ['auto', 'manual'])->default('manual')->after('auto_deploy');
        });

        // Default existing non-prod envs to 'auto' (the safer-to-iterate setting),
        // production stays 'manual' (the safer-for-customers setting).
        DB::table('environments')->where('type', '!=', 'production')->update(['deploy_mode' => 'auto']);
    }

    public function down(): void
    {
        Schema::table('environments', function (Blueprint $table): void {
            $table->dropColumn('deploy_mode');
        });
    }
};
