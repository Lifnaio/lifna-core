<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('environments', function (Blueprint $table): void {
            // False keeps existing environments on their own commands; new previews opt in when created.
            $table->boolean('inherit_commands')->default(false)->after('deploy_commands');
        });
    }

    public function down(): void
    {
        Schema::table('environments', function (Blueprint $table): void {
            $table->dropColumn('inherit_commands');
        });
    }
};
