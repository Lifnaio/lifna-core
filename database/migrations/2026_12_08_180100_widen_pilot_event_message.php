<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Failure events carry command output, which routinely exceeds varchar(255).
    public function up(): void
    {
        Schema::table('pilot_events', function (Blueprint $table): void {
            $table->text('message')->change();
        });
    }

    public function down(): void
    {
        DB::table('pilot_events')->update(['message' => DB::raw('SUBSTR(message, 1, 255)')]);
        Schema::table('pilot_events', function (Blueprint $table): void {
            $table->string('message')->change();
        });
    }
};
