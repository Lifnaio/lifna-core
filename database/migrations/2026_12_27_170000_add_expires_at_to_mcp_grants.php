<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mcp_grants', function (Blueprint $table): void {
            // Hard end of the connection: refreshing tokens never moves it.
            $table->timestamp('expires_at')->nullable()->after('refresh_expires_at');
            // Lowest days-left warning already emailed (30, 7, then 0 for "has expired").
            $table->unsignedSmallInteger('expiry_warned_days')->nullable()->after('expires_at');
        });

        DB::table('mcp_grants')->whereNull('expires_at')->orderBy('id')->each(function (object $grant): void {
            DB::table('mcp_grants')->where('id', $grant->id)->update([
                'expires_at' => now()->parse($grant->created_at ?? now())->addDays(365),
            ]);
        });
    }

    public function down(): void
    {
        Schema::table('mcp_grants', function (Blueprint $table): void {
            $table->dropColumn(['expires_at', 'expiry_warned_days']);
        });
    }
};
