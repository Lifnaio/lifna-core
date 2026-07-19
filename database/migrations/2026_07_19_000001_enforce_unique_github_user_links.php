<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')
            ->select('github_id')
            ->whereNotNull('github_id')
            ->groupBy('github_id')
            ->havingRaw('COUNT(*) > 1')
            ->pluck('github_id')
            ->each(function (string $githubId): void {
                $keeperId = DB::table('users')
                    ->where('github_id', $githubId)
                    ->orderByDesc('github_connected_at')
                    ->orderByDesc('id')
                    ->value('id');

                DB::table('users')
                    ->where('github_id', $githubId)
                    ->where('id', '<>', $keeperId)
                    ->update([
                        'github_id' => null,
                        'github_username' => null,
                        'github_token' => null,
                        'github_connected_at' => null,
                    ]);
            });

        Schema::table('users', function (Blueprint $table): void {
            $table->dropIndex(['github_id']);
            $table->unique('github_id');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique(['github_id']);
            $table->index('github_id');
        });
    }
};
