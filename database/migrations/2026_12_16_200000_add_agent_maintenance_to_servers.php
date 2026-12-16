<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->json('agent_upgrade')->nullable()->after('pod_version');
            $table->boolean('reboot_required')->default(false)->after('agent_upgrade');
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->dropColumn(['agent_upgrade', 'reboot_required']);
        });
    }
};
