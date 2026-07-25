<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('client_tasks', function (Blueprint $table): void {
            $table->foreignId('agency_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('client_tasks')->whereNull('agency_id')->delete();

        Schema::table('client_tasks', function (Blueprint $table): void {
            $table->foreignId('agency_id')->nullable(false)->change();
        });
    }
};
