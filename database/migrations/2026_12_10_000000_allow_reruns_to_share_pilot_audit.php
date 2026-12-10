<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // A rerun is a second run for the same audit's advisories, so the audit link can't be unique.
    public function up(): void
    {
        Schema::table('pilot_tasks', function (Blueprint $table): void {
            // MySQL needs another index on the column before the unique one backing the FK can go.
            $table->index('security_audit_id');
            $table->dropUnique(['security_audit_id']);
        });
    }

    public function down(): void
    {
        Schema::table('pilot_tasks', function (Blueprint $table): void {
            $table->unique('security_audit_id');
            $table->dropIndex(['security_audit_id']);
        });
    }
};
