<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->providers(['local', 'manual', 'hetzner', 'digitalocean', 'ovhcloud']);
    }

    public function down(): void
    {
        DB::table('servers')->where('provider', 'ovhcloud')->update(['provider' => 'manual']);
        $this->providers(['local', 'manual', 'hetzner', 'digitalocean']);
    }

    /** @param list<string> $providers */
    private function providers(array $providers): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE servers MODIFY provider ENUM('" . implode("','", $providers) . "') NOT NULL DEFAULT 'manual'");

            return;
        }

        // SQLite enforces enums with a CHECK constraint, which only a table rebuild can change.
        Schema::table('servers', function (Blueprint $table) use ($providers): void {
            $table->enum('provider', $providers)->default('manual')->change();
        });
    }
};
