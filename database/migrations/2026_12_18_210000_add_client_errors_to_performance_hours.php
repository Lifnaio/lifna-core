<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('performance_hours', function (Blueprint $table): void {
            $table->unsignedInteger('client_errors')->default(0)->after('server_errors');
        });
    }

    public function down(): void
    {
        Schema::table('performance_hours', function (Blueprint $table): void {
            $table->dropColumn('client_errors');
        });
    }
};
