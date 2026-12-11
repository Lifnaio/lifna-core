<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('environments', function (Blueprint $table): void {
            // Null means the control plane's own Docker host, so existing environments need no backfill.
            $table->foreignId('server_id')->nullable()->after('site_id')->constrained()->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('environments', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('server_id');
        });
    }
};
