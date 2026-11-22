<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('site_domains', function (Blueprint $table): void {
            $table->string('resend_domain_id')->nullable()->after('check_error');
            $table->string('resend_domain_status', 40)->nullable()->after('resend_domain_id');
            $table->json('resend_dns_records')->nullable()->after('resend_domain_status');
            $table->timestamp('resend_last_checked_at')->nullable()->after('resend_dns_records');
            $table->string('resend_check_error', 500)->nullable()->after('resend_last_checked_at');
        });
    }

    public function down(): void
    {
        Schema::table('site_domains', function (Blueprint $table): void {
            $table->dropColumn([
                'resend_domain_id',
                'resend_domain_status',
                'resend_dns_records',
                'resend_last_checked_at',
                'resend_check_error',
            ]);
        });
    }
};
