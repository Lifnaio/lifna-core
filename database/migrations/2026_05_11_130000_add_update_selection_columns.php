<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('security_update_packages', function (Blueprint $table): void {
            $table->boolean('selected')->default(true)->after('advisory_url');
        });

        Schema::table('security_update_runs', function (Blueprint $table): void {
            $table->string('source_branch')->nullable()->after('branch_name');
        });
    }

    public function down(): void
    {
        Schema::table('security_update_packages', function (Blueprint $table): void {
            $table->dropColumn('selected');
        });

        Schema::table('security_update_runs', function (Blueprint $table): void {
            $table->dropColumn('source_branch');
        });
    }
};
