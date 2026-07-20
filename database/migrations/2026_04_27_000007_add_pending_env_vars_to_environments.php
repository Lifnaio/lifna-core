<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Manual-deploy envs stage env var changes here. The diff between env_vars
     * (active) and pending_env_vars (staged) is shown to the user; clicking Apply
     * promotes pending → active and restarts the container.
     */
    public function up(): void
    {
        Schema::table('environments', function (Blueprint $table): void {
            $table->text('pending_env_vars')->nullable()->after('env_vars');
        });
    }

    public function down(): void
    {
        Schema::table('environments', function (Blueprint $table): void {
            $table->dropColumn('pending_env_vars');
        });
    }
};
