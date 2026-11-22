<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pilot_tasks', function (Blueprint $table): void {
            $table->foreignId('security_audit_id')->nullable()->unique()->constrained()->nullOnDelete();
        });
        Schema::create('pilot_task_findings', function (Blueprint $table): void {
            $table->foreignId('pilot_task_id')->constrained()->cascadeOnDelete();
            $table->foreignId('security_finding_id')->constrained()->cascadeOnDelete();
            $table->primary(['pilot_task_id', 'security_finding_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pilot_task_findings');
        Schema::table('pilot_tasks', function (Blueprint $table): void {
            $table->dropForeign(['security_audit_id']);
            $table->dropUnique(['security_audit_id']);
            $table->dropColumn('security_audit_id');
        });
    }
};
