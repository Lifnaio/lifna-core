<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            // 0 keeps previews running until someone stops or removes them.
            $table->unsignedInteger('preview_auto_stop_minutes')->default(60)->after('preview_env_count');
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->dropColumn('preview_auto_stop_minutes');
        });
    }
};
