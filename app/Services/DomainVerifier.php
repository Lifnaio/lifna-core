<?php

namespace App\Services;

use App\Models\Environment;
use App\Models\Site;
use App\Models\SiteDomain;

/**
 * Verifies a custom domain points at Lifna by resolving CNAME / A records.
 * Works for both site-level (production) and env-level (per-branch) domains —
 * the only difference is the expected CNAME target.
 */
class DomainVerifier
{
    public function verify(Site $site): array
    {
        $primaryDomain = $site->relationLoaded('primaryDomain')
            ? $site->primaryDomain
            : $site->primaryDomain()->first();
        if ($primaryDomain instanceof SiteDomain) {
            return $this->verifySiteDomain($primaryDomain);
        }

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
            $records = $this->dnsRecords($domain, DNS_CNAME);
            foreach ($records as $r) {
                $target = is_string($r['target'] ?? null) ? rtrim($r['target'], '.') : '';
                if (strcasecmp($target, $expected) === 0) {
                    $status = 'verified';
                    break;
                }
            }

            // Allow A record matches against the platform IP if configured
            if (! $expectsBunny && $status !== 'verified' && $platformIp = config('lifna.platform_ip')) {
                $a = $this->dnsRecords($domain, DNS_A);
                foreach ($a as $r) {
                    if (($r['ip'] ?? null) === $platformIp) {
                        $status = 'verified';
                        break;
                    }
                }
            }

            if ($expectsBunny && $status !== 'verified' && $this->hasBunnyEdgeAddress($domain)) {
                $status = 'verified';
            }

            if ($status !== 'verified') {
                $error = $this->notConnectedMessage($domain);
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
            'ssl_status' => $this->sslStatusAfterVerification($status, $site->ssl_status),
        ]);

        return ['status' => $site->domain_status, 'message' => $error ?? 'Verified.'];
    }

    /** @return array{status: string, message: string} */
    public function verifySiteDomain(SiteDomain $domain): array
    {
        $site = $domain->site;
        if (! $site instanceof Site) {
            return ['status' => 'none', 'message' => 'No site found for this domain.'];
        }

        $expected = $this->expectedSiteTarget($site);
        $expectsBunny = $site->hasBunnyCdn() && filled($site->bunnyDnsTarget());
        $error = null;
        $status = 'failed';

        try {
            $records = $this->dnsRecords($domain->domain, DNS_CNAME);
            foreach ($records as $record) {
                $target = is_string($record['target'] ?? null) ? rtrim($record['target'], '.') : '';
                if (strcasecmp($target, $expected) === 0) {
                    $status = 'verified';
                    break;
                }
            }

            if (! $expectsBunny && $status !== 'verified' && $platformIp = config('lifna.platform_ip')) {
                $records = $this->dnsRecords($domain->domain, DNS_A);
                foreach ($records as $record) {
                    if (($record['ip'] ?? null) === $platformIp) {
                        $status = 'verified';
                        break;
                    }
                }
            }

            if ($expectsBunny && $status !== 'verified' && $this->hasBunnyEdgeAddress($domain->domain)) {
                $status = 'verified';
            }

            if ($status !== 'verified') {
                $error = $this->notConnectedMessage($domain->domain);
            }
        } catch (\Throwable $e) {
            $error = 'DNS lookup failed: ' . $e->getMessage();
        }

        $domain->update([
            'domain_status' => $status === 'verified' ? 'verified' : 'pending',
            'verified' => $status === 'verified',
            'last_checked_at' => now(),
            'check_error' => $error,
            'ssl_status' => $this->sslStatusAfterVerification($status, $domain->ssl_status),
        ]);

        if ($domain->is_primary) {
            $site->update([
                'domain_status' => $domain->domain_status,
                'custom_domain_verified' => $domain->verified,
                'domain_last_checked_at' => $domain->last_checked_at,
                'domain_check_error' => $domain->check_error,
                'ssl_status' => $domain->ssl_status,
            ]);
        }

        return ['status' => $domain->domain_status, 'message' => $error ?? 'Verified.'];
    }

    /** The host a production domain has to point at. */
    public function expectedSiteTarget(Site $site): string
    {
        if ($site->hasBunnyCdn() && $site->bunnyDnsTarget()) {
            return $site->bunnyDnsTarget();
        }

        return $site->slug . '.' . $site->siteDomain();
    }

    /**
     * The record to add at the DNS provider. A root domain can't hold a CNAME next to its other
     * records, so it needs the provider's ALIAS kind instead.
     *
     * @return array{type: string, name: string, value: string, root: bool}
     */
    public function dnsRecord(string $domain, string $target): array
    {
        $labels = explode('.', $domain);
        $suffixLength = count($labels) > 2 && preg_match('/\.(?:co|com|org|net|gov|ac|edu|me|ltd|plc|sch|or|ne)\.[a-z]{2}$/i', $domain) === 1 ? 2 : 1;
        $name = implode('.', array_slice($labels, 0, -($suffixLength + 1)));

        return ['type' => $name === '' ? 'ALIAS' : 'CNAME', 'name' => $name === '' ? '@' : $name, 'value' => $target, 'root' => $name === ''];
    }

    /** Says what DNS answers today, and leaves the record to add to the page, which knows the current target. */
    private function notConnectedMessage(string $domain): string
    {
        foreach ([DNS_CNAME => 'target', DNS_A => 'ip', DNS_AAAA => 'ipv6'] as $type => $key) {
            $found = $this->dnsRecords($domain, $type)[0][$key] ?? null;
            if (is_string($found) && $found !== '') {
                return 'Points at ' . rtrim($found, '.') . ', not at Lifna.';
            }
        }

        return 'No DNS record found yet.';
    }

    private function hasBunnyEdgeAddress(string $domain): bool
    {
        foreach (array_merge($this->dnsRecords($domain, DNS_A), $this->dnsRecords($domain, DNS_AAAA)) as $record) {
            $ip = $record['ip'] ?? $record['ipv6'] ?? null;
            if (! is_string($ip)) {
                continue;
            }
            if ($ip === '') {
                continue;
            }

            $host = $this->reverseDns($ip);
            if (is_string($host) && str_ends_with(strtolower(rtrim($host, '.')), '.bunnyinfra.net')) {
                return true;
            }
        }

        return false;
    }

    /** @return array<int, array<string, mixed>> */
    protected function dnsRecords(string $domain, int $type): array
    {
        return @dns_get_record($domain, $type) ?: [];
    }

    protected function reverseDns(string $ip): ?string
    {
        $host = @gethostbyaddr($ip);

        return $host && $host !== $ip ? $host : null;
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
        $expected = parse_url($env->url, PHP_URL_HOST) ?: ($env->slug . '.' . $env->site->slug . '.' . ($env->site instanceof Site ? $env->site->siteDomain() : config('lifna.domain')));
        $domain = $env->custom_domain;
        $error = null;
        $status = 'failed';

        try {
            $records = $this->dnsRecords($domain, DNS_CNAME);
            foreach ($records as $r) {
                $target = is_string($r['target'] ?? null) ? rtrim($r['target'], '.') : '';
                if (strcasecmp($target, $expected) === 0) {
                    $status = 'verified';
                    break;
                }
            }
            if ($status !== 'verified' && $platformIp = config('lifna.platform_ip')) {
                $a = $this->dnsRecords($domain, DNS_A);
                foreach ($a as $r) {
                    if (($r['ip'] ?? null) === $platformIp) {
                        $status = 'verified';
                        break;
                    }
                }
            }
            if ($status !== 'verified') {
                $error = $this->notConnectedMessage($domain);
            }
        } catch (\Throwable $e) {
            $error = 'DNS lookup failed: ' . $e->getMessage();
        }

        $env->update([
            'domain_status' => $status === 'verified' ? 'verified' : 'pending',
            'custom_domain_verified' => $status === 'verified',
            'domain_last_checked_at' => now(),
            'domain_check_error' => $error,
            'ssl_status' => $this->sslStatusAfterVerification($status, $env->ssl_status),
        ]);

        return ['status' => $env->domain_status, 'message' => $error ?? 'Verified.'];
    }

    private function sslStatusAfterVerification(string $domainStatus, ?string $currentSslStatus): string
    {
        if ($domainStatus !== 'verified') {
            return 'none';
        }

        return $currentSslStatus === 'active' ? 'active' : 'pending';
    }
}
