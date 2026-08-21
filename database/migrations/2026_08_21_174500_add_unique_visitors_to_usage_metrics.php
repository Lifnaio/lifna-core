<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('usage_records', function (Blueprint $table): void {
            $table->unsignedBigInteger('unique_visitors')->nullable()->after('visits');
        });

        Schema::table('usage_snapshots', function (Blueprint $table): void {
            $table->unsignedBigInteger('unique_visitors')->nullable()->after('visits');
        });
    }

    public function down(): void
    {
        Schema::table('usage_snapshots', function (Blueprint $table): void {
            $table->dropColumn('unique_visitors');
        });

        Schema::table('usage_records', function (Blueprint $table): void {
            $table->dropColumn('unique_visitors');
        });
    }
};
