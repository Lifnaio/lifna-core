<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deletion_requests', function (Blueprint $table): void {
            // Set while a pending deletion is held up by a server, and shown to people as it is.
            $table->text('waiting_reason')->nullable()->after('reason');
        });
    }

    public function down(): void
    {
        Schema::table('deletion_requests', function (Blueprint $table): void {
            $table->dropColumn('waiting_reason');
        });
    }
};
