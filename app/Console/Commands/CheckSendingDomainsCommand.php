<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Models\SiteSendingDomain;
use App\Services\EnvironmentService;
use App\Services\SiteEmailService;
use Illuminate\Console\Command;

class CheckSendingDomainsCommand extends Command
{
    protected $signature = 'lifna:check-sending-domains';

    protected $description = 'Refresh unverified email sending domains from Resend and give relay sites their own sending key';

    public function handle(SiteEmailService $email, EnvironmentService $environments): int
    {
        $checked = $verified = 0;

        // Past 72 hours a domain nobody asked to verify is abandoned, but one Resend is
        // still checking is worth following.
        SiteSendingDomain::query()
            ->whereNotNull('resend_domain_id')
            ->where('status', '!=', 'verified')
            ->where(fn ($query) => $query
                ->whereIn('status', ['pending', 'temporary_failure', 'partially_verified'])
                ->orWhere('created_at', '>=', now()->subHours(72)))
            ->each(function (SiteSendingDomain $domain) use ($email, &$checked, &$verified): void {
                $checked++;
                if ($email->refreshSendingDomain($domain)->isVerified()) {
                    $verified++;
                }
            });

        $keyed = 0;
        Site::query()
            ->where('email_sending_enabled', true)
            ->where('email_use_platform_relay', true)
            ->whereNull('resend_api_key_id')
            ->each(function (Site $site) use ($email, $environments, &$keyed): void {
                if ($email->syncSendingKey($site)) {
                    $keyed++;
                    $environments->restartAll($site, 'own sending key', null);
                }
            });

        $this->info("Checked {$checked} sending domains, {$verified} newly verified; gave {$keyed} sites their own sending key.");

        return self::SUCCESS;
    }
}
