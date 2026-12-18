<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->foreignId('sending_domain_id')->nullable()->after('relay_from_name')
                ->constrained('site_sending_domains')->nullOnDelete();
            $table->string('resend_api_key_id')->nullable()->after('sending_domain_id');
            $table->text('resend_api_key')->nullable()->after('resend_api_key_id');
            $table->string('resend_api_key_domain_id')->nullable()->after('resend_api_key');
        });

        $sites = DB::table('sites')->whereNotNull('relay_from_address')->get(['id', 'relay_from_address']);
        foreach ($sites as $site) {
            $domain = strtolower(substr(strrchr((string) $site->relay_from_address, '@') ?: '', 1));
            $sendingDomainId = DB::table('site_sending_domains')
                ->where('site_id', $site->id)
                ->where('domain', $domain)
                ->value('id');

            if ($sendingDomainId) {
                DB::table('sites')->where('id', $site->id)->update(['sending_domain_id' => $sendingDomainId]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('sites', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('sending_domain_id');
            $table->dropColumn(['resend_api_key_id', 'resend_api_key', 'resend_api_key_domain_id']);
        });
    }
};
