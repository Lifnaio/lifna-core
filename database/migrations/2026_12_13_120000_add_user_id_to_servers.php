<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            // A customer's own server. Restrict, not null-out, on delete: a server that lost its
            // owner must never quietly become a shared Pod.
            $table->foreignId('user_id')->nullable()->after('agency_id')->constrained()->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('user_id');
        });
    }
};
