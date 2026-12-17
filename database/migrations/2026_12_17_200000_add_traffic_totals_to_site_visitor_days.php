<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_visitor_days', function (Blueprint $table): void {
            $table->unsignedBigInteger('requests')->default(0)->after('page_views');
            $table->unsignedBigInteger('bandwidth_bytes')->default(0)->after('requests');
        });
    }

    public function down(): void
    {
        Schema::table('site_visitor_days', function (Blueprint $table): void {
            $table->dropColumn(['requests', 'bandwidth_bytes']);
        });
    }
};
