<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            // Project-level env vars inherited by all environments (encrypted JSON).
            $table->text('env_vars')->nullable()->after('agency_markup');
            // Per-site sanitize overrides: extra rules / disabled defaults / custom SQL.
            $table->json('sanitize_overrides')->nullable()->after('env_vars');
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->dropColumn(['env_vars', 'sanitize_overrides']);
        });
    }
};
