<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('environment_workers', function (Blueprint $table): void {
            // Null keeps the schedule in UTC, which is how every job ran before time zones could be chosen.
            $table->string('timezone', 64)->nullable()->after('schedule');
        });
    }

    public function down(): void
    {
        Schema::table('environment_workers', function (Blueprint $table): void {
            $table->dropColumn('timezone');
        });
    }
};
