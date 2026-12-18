<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('security_findings', function (Blueprint $table): void {
            $table->string('ecosystem', 20)->default('composer')->after('package');
            $table->json('lockfiles')->nullable()->after('ecosystem');
        });
    }

    public function down(): void
    {
        Schema::table('security_findings', function (Blueprint $table): void {
            $table->dropColumn(['ecosystem', 'lockfiles']);
        });
    }
};
