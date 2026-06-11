<?php

namespace App\Services;

use App\Models\Environment;
use App\Models\Site;

/**
 * Verifies a custom domain points at Lifna by resolving CNAME / A records.
 * Works for both site-level (production) and env-level (per-branch) domains —
 * the only difference is the expected CNAME target.
 */
class DomainVerifier
{
    public function verify(Site $site): array
    {
        if (! $site->custom_domain) {
            return ['status' => 'none', 'message' => 'No custom domain set.'];
        }

        $expected = $this->expectedSiteTarget($site);
        $expectsBunny = $site->hasBunnyCdn() && filled($site->bunnyDnsTarget());
        $domain = $site->custom_domain;
        $error = null;
        $status = 'failed';

        try {
            // Look up CNAME first (preferred), fall back to A records that match Lifna's IP set
            $records = @dns_get_record($domain, DNS_CNAME) ?: [];
            foreach ($records as $r) {
                $target = rtrim($r['target'] ?? '', '.');
                if (strcasecmp($target, $expected) === 0) {
                    $status = 'verified';
                    break;
                }
            }

            // Allow A record matches against the platform IP if configured
            if (! $expectsBunny && $status !== 'verified' && $platformIp = config('lifna.platform_ip')) {
                $a = @dns_get_record($domain, DNS_A) ?: [];
                foreach ($a as $r) {
                    if (($r['ip'] ?? null) === $platformIp) {
                        $status = 'verified';
                        break;
                    }
                }
            }

            if ($status !== 'verified') {
                $error = "Could not resolve {$domain} to {$expected}. Add a CNAME record pointing at {$expected}.";
            }
        } catch (\Throwable $e) {
            $error = 'DNS lookup failed: ' . $e->getMessage();
        }

        $site->update([
            'domain_status' => $status === 'verified' ? 'verified' : 'pending',
            'custom_domain_verified' => $status === 'verified',
            'domain_last_checked_at' => now(),
            'domain_check_error' => $error,
            // SSL is auto-issued by Traefik/Let's Encrypt once DNS verifies. Reflect that here:
            'ssl_status' => $status === 'verified' ? 'pending' : 'none',
        ]);

        return ['status' => $site->domain_status, 'message' => $error ?? 'Verified.'];
    }

    private function expectedSiteTarget(Site $site): string
    {
        if ($site->hasBunnyCdn() && $site->bunnyDnsTarget()) {
            return $site->bunnyDnsTarget();
        }

        return $site->slug . '.' . config('lifna.domain');
    }

    /**
     * Verify a per-branch custom domain on a non-prod environment. The expected
     * CNAME target is the env's own *.lifna.io subdomain (e.g. develop.<slug>.lifna.io).
     */
    public function verifyEnvironment(Environment $env): array
    {
        if (! $env->custom_domain) {
            return ['status' => 'none', 'message' => 'No custom domain set on this environment.'];
        }

        // The env's URL host is the natural CNAME target (it's already the *.lifna.io subdomain).
        $expected = parse_url($env->url, PHP_URL_HOST) ?: ($env->slug . '.' . $env->site->slug . '.' . config('lifna.domain'));
        $domain = $env->custom_domain;
        $error = null;
        $status = 'failed';

        try {
            $records = @dns_get_record($domain, DNS_CNAME) ?: [];
            foreach ($records as $r) {
                $target = rtrim($r['target'] ?? '', '.');
                if (strcasecmp($target, $expected) === 0) {
                    $status = 'verified';
                    break;
                }
            }
            if ($status !== 'verified' && $platformIp = config('lifna.platform_ip')) {
                $a = @dns_get_record($domain, DNS_A) ?: [];
                foreach ($a as $r) {
                    if (($r['ip'] ?? null) === $platformIp) {
                        $status = 'verified';
                        break;
                    }
                }
            }
            if ($status !== 'verified') {
                $error = "Could not resolve {$domain} to {$expected}. Add a CNAME record pointing at {$expected}.";
            }
        } catch (\Throwable $e) {
            $error = 'DNS lookup failed: ' . $e->getMessage();
        }

        $env->update([
            'domain_status' => $status === 'verified' ? 'verified' : 'pending',
            'custom_domain_verified' => $status === 'verified',
            'domain_last_checked_at' => now(),
            'domain_check_error' => $error,
            'ssl_status' => $status === 'verified' ? 'pending' : 'none',
        ]);

        return ['status' => $env->domain_status, 'message' => $error ?? 'Verified.'];
    }
}
