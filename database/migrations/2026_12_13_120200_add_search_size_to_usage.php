<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('usage_records', function (Blueprint $table): void {
            $table->unsignedBigInteger('search_size_bytes')->default(0)->after('files_size_bytes');
        });
        Schema::table('usage_snapshots', function (Blueprint $table): void {
            $table->unsignedBigInteger('search_size_bytes')->default(0)->after('files_size_bytes');
        });
    }

    public function down(): void
    {
        Schema::table('usage_records', function (Blueprint $table): void {
            $table->dropColumn('search_size_bytes');
        });
        Schema::table('usage_snapshots', function (Blueprint $table): void {
            $table->dropColumn('search_size_bytes');
        });
    }
};
