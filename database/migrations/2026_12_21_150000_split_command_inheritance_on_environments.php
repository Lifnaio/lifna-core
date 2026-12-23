<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('environments', function (Blueprint $table): void {
            $table->boolean('inherit_build_commands')->default(false)->after('deploy_commands');
            $table->boolean('inherit_deploy_commands')->default(false)->after('inherit_build_commands');
        });

        // One switch used to cover both, so each environment keeps doing exactly what it did.
        DB::table('environments')->update([
            'inherit_build_commands' => DB::raw('inherit_commands'),
            'inherit_deploy_commands' => DB::raw('inherit_commands'),
        ]);

        Schema::table('environments', function (Blueprint $table): void {
            $table->dropColumn('inherit_commands');
        });
    }

    public function down(): void
    {
        Schema::table('environments', function (Blueprint $table): void {
            $table->boolean('inherit_commands')->default(false)->after('deploy_commands');
        });

        DB::table('environments')->where('inherit_build_commands', true)->where('inherit_deploy_commands', true)->update(['inherit_commands' => true]);

        Schema::table('environments', function (Blueprint $table): void {
            $table->dropColumn(['inherit_build_commands', 'inherit_deploy_commands']);
        });
    }
};
