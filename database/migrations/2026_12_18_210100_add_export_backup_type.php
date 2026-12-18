<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->setTypes(['manual', 'automated', 'pre_deploy', 'pre_sync', 'export']);
    }

    public function down(): void
    {
        DB::table('backups')->where('type', 'export')->update(['type' => 'manual']);
        $this->setTypes(['manual', 'automated', 'pre_deploy', 'pre_sync']);
    }

    /** @param  list<string>  $types */
    private function setTypes(array $types): void
    {
        // SQLite (the test database) keeps enums as a CHECK constraint that only a table rebuild can change.
        if (DB::getDriverName() === 'sqlite') {
            Schema::table('backups', function (Blueprint $table) use ($types): void {
                $table->enum('type', $types)->default('automated')->change();
            });

            return;
        }

        $list = implode(',', array_map(fn (string $type): string => "'{$type}'", $types));
        DB::statement("ALTER TABLE backups MODIFY type ENUM({$list}) NOT NULL DEFAULT 'automated'");
    }
};
