<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Services\Infrastructure\PodDns;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Removes what a site has in Lifna's Bunny and Resend accounts. Their ids go with the site record, so this
 * must finish first. Each id is cleared once its item is gone, so another try only does what is left.
 */
class SiteProviderCleaner
{
    public function __construct(
        private readonly BunnyCdnService $bunny,
        private readonly ResendDomainService $resend,
        private readonly PodDns $dns,
    ) {}

    /** @return string|null what could not be removed yet, or null once nothing is left */
    public function cleanSite(Site $site, string &$log): ?string
    {
        // Also for servers that are disconnected or that an earlier try missed: their address can pass to someone else.
        foreach (Environment::withTrashed()->where('site_id', $site->id)->with('server')->get() as $env) {
            $this->removeDnsRecord($env);
        }

        $left = [];
        if (! $this->removePullZone($site, $log)) {
            $left[] = 'CDN settings';
        }
        if (! $this->removeSending($site, $log)) {
            $left[] = 'email sending settings';
        }

        return $left === [] ? null : 'The site is off its servers, but its ' . implode(' and ', $left) . ' could not be removed yet.';
    }

    private function removeDnsRecord(Environment $env): void
    {
        $host = parse_url((string) $env->url, PHP_URL_HOST);
        if (is_string($host) && $env->server instanceof Server && ! $env->server->isLocal()) {
            $this->dns->remove($host, $env->server);
        }
    }

    private function removePullZone(Site $site, string &$log): bool
    {
        if (! filled($site->bunny_pull_zone_id)) {
            return true;
        }
        $zone = $site->bunny_pull_zone_name ?: "#{$site->bunny_pull_zone_id}";
        if (! $this->bunny->configured()) {
            $log .= "Bunny is not set up on this Lifna install, so pull zone {$zone} was not removed\n";

            return true;
        }

        try {
            $this->bunny->deletePullZone($site);
        } catch (Throwable $e) {
            $this->failed($site, "Bunny pull zone {$zone}", $e, $log);

            return false;
        }
        $log .= "Deleted Bunny pull zone: {$zone}\n";

        return true;
    }

    private function removeSending(Site $site, string &$log): bool
    {
        $domains = $site->sendingDomains()->get();
        if (! $this->resend->configured()) {
            if ($site->resend_api_key_id || $domains->contains(fn ($domain): bool => filled($domain->resend_domain_id))) {
                $log .= "Resend is not set up on this Lifna install, so the site's sending key and domains were not removed\n";
            }

            return true;
        }

        $done = true;
        if ($site->resend_api_key_id) {
            try {
                $this->resend->deleteKey((string) $site->resend_api_key_id);
                $site->update(['resend_api_key_id' => null, 'resend_api_key' => null, 'resend_api_key_domain_id' => null]);
                $log .= "Revoked Resend sending key\n";
            } catch (Throwable $e) {
                $this->failed($site, 'Resend sending key', $e, $log);
                $done = false;
            }
        }
        foreach ($domains as $domain) {
            try {
                $this->resend->delete($domain);
                $domain->delete();
                $log .= "Deleted Resend sending domain: {$domain->domain}\n";
            } catch (Throwable $e) {
                $this->failed($site, "Resend sending domain {$domain->domain}", $e, $log);
                $done = false;
            }
        }

        return $done;
    }

    private function failed(Site $site, string $what, Throwable $e, string &$log): void
    {
        $log .= "Could not remove {$what}: {$e->getMessage()}\n";
        Log::warning('Could not remove a deleted site from a provider', ['site' => $site->slug, 'what' => $what, 'error' => $e->getMessage()]);
    }
}
