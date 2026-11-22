<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('site_domains', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('site_id')->constrained()->cascadeOnDelete();
            $table->string('domain')->unique();
            $table->boolean('is_primary')->default(false);
            $table->boolean('verified')->default(false);
            $table->enum('domain_status', ['none', 'pending', 'verified', 'failed'])->default('pending');
            $table->enum('ssl_status', ['none', 'pending', 'active', 'failed'])->default('none');
            $table->timestamp('last_checked_at')->nullable();
            $table->string('check_error', 500)->nullable();
            $table->timestamps();

            $table->index(['site_id', 'is_primary']);
        });

        DB::table('sites')
            ->whereNotNull('custom_domain')
            ->orderBy('id')
            ->get()
            ->each(function (object $site): void {
                DB::table('site_domains')->insert([
                    'site_id' => $site->id,
                    'domain' => strtolower((string) $site->custom_domain),
                    'is_primary' => true,
                    'verified' => (bool) $site->custom_domain_verified,
                    'domain_status' => $site->domain_status ?? ((bool) $site->custom_domain_verified ? 'verified' : 'pending'),
                    'ssl_status' => $site->ssl_status ?? 'none',
                    'last_checked_at' => $site->domain_last_checked_at,
                    'check_error' => $site->domain_check_error,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('site_domains');
    }
};
