<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('environments', function (Blueprint $table): void {
            // Off so a preview built from a pull request never gets Production's secrets unless someone chooses that.
            $table->boolean('share_env_vars_with_previews')->default(false)->after('env_vars_inheritable');
        });
    }

    public function down(): void
    {
        Schema::table('environments', function (Blueprint $table): void {
            $table->dropColumn('share_env_vars_with_previews');
        });
    }
};
