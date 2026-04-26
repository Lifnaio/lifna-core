<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // env_vars stores Crypt::encryptString output (an opaque blob, not JSON).
        // The original JSON column type causes MySQL to reject non-JSON values.
        DB::statement('ALTER TABLE environments MODIFY env_vars TEXT NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE environments MODIFY env_vars JSON NULL');
    }
};
