<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('local_access_tokens', function (Blueprint $table): void {
            $table->timestamp('verified_at')->nullable()->after('last_used_at');
            $table->timestamp('failed_at')->nullable()->after('verified_at');
            $table->string('failure_reason')->nullable()->after('failed_at');
        });

        // A token was only marked as used after it was accepted, so projects connected before this stay connected.
        DB::table('local_access_tokens')->whereNotNull('last_used_at')->update(['verified_at' => DB::raw('last_used_at')]);
    }

    public function down(): void
    {
        Schema::table('local_access_tokens', function (Blueprint $table): void {
            $table->dropColumn(['verified_at', 'failed_at', 'failure_reason']);
        });
    }
};
