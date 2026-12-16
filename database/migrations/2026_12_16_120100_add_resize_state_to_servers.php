<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->string('resizing_to', 30)->nullable()->after('provider_server_type');
            $table->timestamp('resize_started_at')->nullable()->after('resizing_to');
            $table->timestamp('last_resized_at')->nullable()->after('resize_started_at');
            $table->string('resize_error', 500)->nullable()->after('last_resized_at');
        });
    }

    public function down(): void
    {
        Schema::table('servers', function (Blueprint $table): void {
            $table->dropColumn(['resizing_to', 'resize_started_at', 'last_resized_at', 'resize_error']);
        });
    }
};
