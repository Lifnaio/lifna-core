<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            // Previews cost money while they run, so nothing starts or deploys one unless the site opts in.
            $table->boolean('preview_auto_start')->default(false)->after('preview_auto_stop_minutes');
            $table->boolean('preview_auto_deploy')->default(false)->after('preview_auto_start');
            $table->boolean('preview_cleanup_on_close')->default(true)->after('preview_auto_deploy');
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->dropColumn(['preview_auto_start', 'preview_auto_deploy', 'preview_cleanup_on_close']);
        });
    }
};
