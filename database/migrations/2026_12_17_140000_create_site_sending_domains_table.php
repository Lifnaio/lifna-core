<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_sending_domains', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->string('domain');
            $table->string('region', 40)->default('eu-west-1');
            $table->string('resend_domain_id')->nullable();
            $table->string('status', 40)->default('not_started');
            $table->json('dns_records')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->string('check_error', 500)->nullable();
            $table->timestamps();

            // Resend holds each domain once per account, and every site shares Lifna's account.
            $table->unique('domain');
        });

        // Carry over sender domains set up on the old hosting-domain rows so nobody repeats DNS work.
        $rows = DB::table('site_domains')->whereNotNull('resend_domain_id')->orderBy('id')->get();
        $seen = [];
        foreach ($rows as $row) {
            $domain = strtolower((string) $row->domain);
            if (isset($seen[$domain])) {
                continue;
            }
            $seen[$domain] = true;
            $status = $row->resend_domain_status ?: 'not_started';

            DB::table('site_sending_domains')->insert([
                'site_id' => $row->site_id,
                'domain' => $domain,
                'region' => config('lifna.resend.region', 'eu-west-1'),
                'resend_domain_id' => $row->resend_domain_id,
                'status' => $status,
                'dns_records' => $row->resend_dns_records,
                'last_checked_at' => $row->resend_last_checked_at,
                'verified_at' => $status === 'verified' ? ($row->resend_last_checked_at ?? now()) : null,
                'check_error' => $row->resend_check_error,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('site_sending_domains');
    }
};
