<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->boolean('autoscale_enabled')->default(false)->after('resize_error');
            $table->string('autoscale_max_server_type', 30)->nullable()->after('autoscale_enabled');
            $table->unsignedTinyInteger('autoscale_window_hour')->default(3)->after('autoscale_max_server_type');
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->dropColumn(['autoscale_enabled', 'autoscale_max_server_type', 'autoscale_window_hour']);
        });
    }
};
