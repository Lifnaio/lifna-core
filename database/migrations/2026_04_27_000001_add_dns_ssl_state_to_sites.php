<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->enum('domain_status', ['none', 'pending', 'verified', 'failed'])
                ->default('none')->after('custom_domain_verified');
            $table->enum('ssl_status', ['none', 'pending', 'active', 'failed'])
                ->default('none')->after('domain_status');
            $table->timestamp('domain_last_checked_at')->nullable()->after('ssl_status');
            $table->string('domain_check_error', 500)->nullable()->after('domain_last_checked_at');
        });
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->dropColumn(['domain_status', 'ssl_status', 'domain_last_checked_at', 'domain_check_error']);
        });
    }
};
