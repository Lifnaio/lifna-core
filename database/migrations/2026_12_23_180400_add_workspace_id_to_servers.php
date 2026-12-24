<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->foreignId('workspace_id')->nullable()->after('agency_id')->constrained()->nullOnDelete();
        });

        // Servers only ever belonged to a person or their agency, so each one starts in that person's own workspace.
        $servers = DB::table('servers')->leftJoin('agencies', 'agencies.id', '=', 'servers.agency_id')
            ->select('servers.id', DB::raw('coalesce(servers.user_id, agencies.owner_id) as owner_id'))->get();
        foreach ($servers->whereNotNull('owner_id')->groupBy('owner_id') as $ownerId => $owned) {
            DB::table('workspaces')->insertOrIgnore(['user_id' => $ownerId, 'created_at' => now(), 'updated_at' => now()]);
            DB::table('servers')->whereIn('id', $owned->pluck('id'))
                ->update(['workspace_id' => DB::table('workspaces')->where('user_id', $ownerId)->value('id')]);
        }
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('workspace_id');
        });
    }
};
