<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('server_billing_periods', function (Blueprint $table): void {
            $table->foreignId('workspace_id')->nullable()->after('user_id')->constrained()->nullOnDelete();
        });
        DB::table('servers')->whereNotNull('workspace_id')->orderBy('id')->select(['id', 'workspace_id'])->each(
            fn (object $server) => DB::table('server_billing_periods')->where('server_id', $server->id)->update(['workspace_id' => $server->workspace_id]),
        );

        // Null means the invoice goes to the person, as every invoice so far has.
        Schema::table('server_invoices', function (Blueprint $table): void {
            $table->foreignId('workspace_id')->nullable()->after('user_id')->constrained()->nullOnDelete();
        });
        // Added before the old one is dropped: MySQL needs an index on user_id for its foreign key at all times.
        Schema::table('server_invoices', function (Blueprint $table): void {
            $table->unique(['user_id', 'workspace_id', 'period_start']);
        });
        Schema::table('server_invoices', function (Blueprint $table): void {
            $table->dropUnique(['user_id', 'period_start']);
        });
    }

    public function down(): void
    {
        // A month billed to a person and a workspace can't be one row per person again.
        if (DB::table('server_invoices')->whereNotNull('workspace_id')->exists()) {
            throw new RuntimeException('Server invoices have been billed to workspaces, so this can no longer be undone.');
        }
        Schema::table('server_invoices', function (Blueprint $table): void {
            $table->unique(['user_id', 'period_start']);
        });
        Schema::table('server_invoices', function (Blueprint $table): void {
            $table->dropUnique(['user_id', 'workspace_id', 'period_start']);
        });
        Schema::table('server_invoices', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('workspace_id');
        });
        Schema::table('server_billing_periods', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('workspace_id');
        });
    }
};
