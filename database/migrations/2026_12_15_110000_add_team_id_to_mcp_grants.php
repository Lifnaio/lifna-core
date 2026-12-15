<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mcp_grants', function (Blueprint $table): void {
            // Set when the person connected a team rather than their own sites.
            $table->foreignId('team_id')->nullable()->after('mcp_client_id')->constrained()->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('mcp_grants', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('team_id');
        });
    }
};
