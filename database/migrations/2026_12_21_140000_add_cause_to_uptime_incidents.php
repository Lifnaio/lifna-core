<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('uptime_incidents', function (Blueprint $table): void {
            // site: the site stopped answering; server: its whole Pod stopped talking to Lifna as well.
            $table->string('cause', 20)->default('site')->after('reason');
        });
    }

    public function down(): void
    {
        Schema::table('uptime_incidents', function (Blueprint $table): void {
            $table->dropColumn('cause');
        });
    }
};
