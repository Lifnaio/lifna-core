<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deployments', function (Blueprint $table): void {
            $table->longText('log')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('UPDATE deployments SET log = LEFT(log, 16000) WHERE OCTET_LENGTH(log) > 65535');
        }

        Schema::table('deployments', function (Blueprint $table): void {
            $table->text('log')->nullable()->change();
        });
    }
};
