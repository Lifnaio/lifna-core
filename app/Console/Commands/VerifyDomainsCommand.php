<?php

namespace App\Console\Commands;

use App\Jobs\EnsureTenantCertificatesJob;
use App\Models\Environment;
use App\Models\Site;
use App\Models\SiteDomain;
use App\Notifications\DnsPendingNotification;
use App\Services\BunnyCdnService;
use App\Services\DomainVerifier;
use App\Services\TraefikRouter;
use Illuminate\Console\Command;

class VerifyDomainsCommand extends Command
{
    protected $signature = 'lifna:verify-domains';

    protected $description = 'Re-check DNS for sites with custom domains; email owners on stuck pending';

    public function handle(DomainVerifier $verifier, TraefikRouter $router, BunnyCdnService $bunny): int
    {
        $checked = $verified = 0;
        $traefikVerified = false;
        Site::whereNotNull('custom_domain')
            ->whereIn('domain_status', ['none', 'pending', 'failed'])
            ->each(function (Site $site) use ($verifier, $bunny, &$checked, &$verified, &$traefikVerified): void {
                $checked++;
                $before = $site->domain_status;
                $verifier->verify($site);
                $site->refresh();

                if ($site->domain_status === 'verified' && $before !== 'verified') {
                    $verified++;
                    $this->line("  verified: {$site->slug} → {$site->custom_domain}");
                }

                if ($site->domain_status === 'verified') {
                    if ($site->hasBunnyCdn() && $site->ssl_status !== 'active') {
                        $this->activateBunnyHostname($site, $site->custom_domain, $bunny);
                    }

                    if ($before !== 'verified') {
                        $traefikVerified = true;
                    }
                }

                // Nudge owner if still pending after 24h since first check
                if ($site->domain_status === 'pending'
                    && $site->domain_last_checked_at
                    && $site->user
                    && $site->updated_at?->lt(now()->subDay())) {
                    $site->user->notify(new DnsPendingNotification($site));
                }
            });

        // The primary domain is checked above, through the site. eachById, because a check changes the filtered column.
        SiteDomain::with('site')
            ->where('verified', false)
            ->where('is_primary', false)
            ->eachById(function (SiteDomain $domain) use ($verifier, &$checked, &$verified, &$traefikVerified): void {
                $checked++;
                $verifier->verifySiteDomain($domain);
                if ($domain->verified) {
                    $verified++;
                    $traefikVerified = true;
                    $this->line("  verified: {$domain->domain}");
                }
            });

        SiteDomain::with('site')
            ->where('verified', true)
            ->whereIn('ssl_status', ['none', 'pending', 'failed'])
            ->each(function (SiteDomain $domain) use ($bunny): void {
                $site = $domain->site;
                if (! $site instanceof Site || ! $site->hasBunnyCdn()) {
                    return;
                }

                $this->activateBunnyHostname($site, $domain->domain, $bunny);
            });

        Site::query()
            ->where('bunny_cdn_enabled', true)
            ->whereNotNull('bunny_pull_zone_id')
            ->whereHas('domains', fn ($domainQuery) => $domainQuery->where('verified', true))
            ->with('domains')
            ->each(function (Site $site) use ($bunny): void {
                try {
                    $bunny->syncCanonicalRedirects($site);
                } catch (\Throwable $e) {
                    $site->update(['bunny_last_error' => $e->getMessage()]);
                    $this->warn("  Bunny canonical redirect sync pending for {$site->slug}: {$e->getMessage()}");
                }
            });

        Environment::whereNotNull('custom_domain')
            ->whereIn('domain_status', ['none', 'pending', 'failed'])
            ->with('site')
            ->each(function (Environment $env) use ($verifier, &$checked, &$verified, &$traefikVerified): void {
                $checked++;
                $before = $env->domain_status;
                $verifier->verifyEnvironment($env);
                $env->refresh();

                if ($env->domain_status === 'verified' && $before !== 'verified') {
                    $verified++;
                    $traefikVerified = true;
                    $this->line("  verified: {$env->site->slug}/{$env->slug} → {$env->custom_domain}");
                }
            });

        if ($traefikVerified) {
            $router->regenerate();
            EnsureTenantCertificatesJob::dispatch()->onQueue('default');
        }

        $this->info("Checked {$checked} domain(s); {$verified} newly verified.");

        return self::SUCCESS;
    }

    private function activateBunnyHostname(Site $site, ?string $hostname, BunnyCdnService $bunny): void
    {
        if (! $hostname) {
            return;
        }

        try {
            $bunny->activateCustomHostnameFor($site, $hostname);
            $bunny->syncCanonicalRedirects($site);
            $this->line("  Bunny hostname active: {$hostname}");
        } catch (\Throwable $e) {
            $site->update(['bunny_last_error' => $e->getMessage()]);
            $this->warn("  Bunny activation pending for {$hostname}: {$e->getMessage()}");
        }
    }
}
