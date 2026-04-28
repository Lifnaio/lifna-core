<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Notifications\DnsPendingNotification;
use App\Services\DomainVerifier;
use Illuminate\Console\Command;

class VerifyDomainsCommand extends Command
{
    protected $signature = 'lifna:verify-domains';

    protected $description = 'Re-check DNS for sites with custom domains; email owners on stuck pending';

    public function handle(DomainVerifier $verifier): int
    {
        $checked = $verified = 0;
        Site::whereNotNull('custom_domain')
            ->whereIn('domain_status', ['none', 'pending', 'failed'])
            ->each(function (Site $site) use ($verifier, &$checked, &$verified) {
                $checked++;
                $before = $site->domain_status;
                $verifier->verify($site);
                $site->refresh();

                if ($site->domain_status === 'verified' && $before !== 'verified') {
                    $verified++;
                    $this->line("  verified: {$site->slug} → {$site->custom_domain}");
                }

                // Nudge owner if still pending after 24h since first check
                if ($site->domain_status === 'pending'
                    && $site->domain_last_checked_at
                    && $site->user
                    && $site->updated_at?->lt(now()->subDay())) {
                    $site->user->notify(new DnsPendingNotification($site));
                }
            });

        $this->info("Checked {$checked} domain(s); {$verified} newly verified.");

        return self::SUCCESS;
    }
}
