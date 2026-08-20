<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Models\SiteDomain;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

class SmokeCheckDomainsCommand extends Command
{
    protected $signature = 'lifna:smoke-check-domains {--site=} {--max-redirs=5}';

    protected $description = 'Smoke check verified live domains and catch redirect loops';

    public function handle(): int
    {
        $maxRedirects = max(0, (int) $this->option('max-redirs'));
        $failures = 0;
        $checked = 0;

        $query = SiteDomain::query()
            ->with('site.productionEnvironment')
            ->where('verified', true)
            ->whereHas('site', fn ($siteQuery) => $siteQuery
                ->whereNotIn('status', ['deleted', 'deleting'])
                ->whereHas('productionEnvironment', fn ($envQuery) => $envQuery
                    ->where('status', 'active')
                    ->whereNotNull('server_path')));

        if ($siteSlug = $this->option('site')) {
            $query->whereHas('site', fn ($siteQuery) => $siteQuery->where('slug', $siteSlug));
        }

        foreach ($query->get() as $domain) {
            $site = $domain->site;
            if (! $site instanceof Site) {
                continue;
            }
            if (blank($domain->domain)) {
                continue;
            }

            $checked++;
            $result = $this->checkDomain((string) $domain->domain, $maxRedirects);
            $prefix = "{$site->slug}: {$domain->domain}";

            if ($result['ok']) {
                $this->line("  ok: {$prefix} -> {$result['final_url']} ({$result['status']})");

                continue;
            }

            $failures++;
            $this->error("  failed: {$prefix} - {$result['message']}");
        }

        if ($failures > 0) {
            $this->error("Checked {$checked} live domain(s); {$failures} failed.");

            return self::FAILURE;
        }

        $this->info("Checked {$checked} live domain(s); all healthy.");

        return self::SUCCESS;
    }

    /**
     * @return array{ok: bool, status: int|null, final_url: string, message: string}
     */
    private function checkDomain(string $domain, int $maxRedirects): array
    {
        $finalUrl = '';
        $status = null;

        foreach (['/', '/user'] as $path) {
            $result = $this->checkUrl('https://' . strtolower($domain) . $path, $maxRedirects);

            if (! $result['ok']) {
                return $result;
            }

            $finalUrl = $result['final_url'];
            $status = $result['status'];
        }

        return [
            'ok' => true,
            'status' => $status,
            'final_url' => $finalUrl,
            'message' => 'OK',
        ];
    }

    /**
     * @return array{ok: bool, status: int|null, final_url: string, message: string}
     */
    private function checkUrl(string $url, int $maxRedirects): array
    {
        $seen = [];

        for ($redirects = 0; $redirects <= $maxRedirects; $redirects++) {
            $normalizedUrl = $this->normalizeUrl($url);
            $seen[$normalizedUrl] = true;

            try {
                $response = $this->request($url);
            } catch (Throwable $e) {
                return $this->failure(null, $url, $e->getMessage());
            }

            $status = $response->status();

            if ($status >= 200 && $status < 300) {
                return [
                    'ok' => true,
                    'status' => $status,
                    'final_url' => $url,
                    'message' => 'OK',
                ];
            }

            if ($status >= 300 && $status < 400) {
                $location = $response->header('Location');
                if (! is_string($location) || trim($location) === '') {
                    return $this->failure($status, $url, 'Redirect response is missing a Location header.');
                }

                $nextUrl = $this->resolveRedirect($url, $location);
                $normalizedNextUrl = $this->normalizeUrl($nextUrl);

                if (parse_url($url, PHP_URL_SCHEME) === 'https' && parse_url($nextUrl, PHP_URL_SCHEME) === 'http') {
                    return $this->failure($status, $url, "HTTPS URL redirected to insecure URL {$nextUrl}.");
                }

                if ($normalizedNextUrl === $normalizedUrl) {
                    return $this->failure($status, $url, "Self-redirect detected to {$nextUrl}.");
                }

                if (isset($seen[$normalizedNextUrl])) {
                    return $this->failure($status, $url, "Redirect loop detected to {$nextUrl}.");
                }

                $url = $nextUrl;

                continue;
            }

            return $this->failure($status, $url, "Unexpected HTTP status {$status}.");
        }

        return $this->failure(null, $url, "Exceeded {$maxRedirects} redirects.");
    }

    private function request(string $url): Response
    {
        $client = Http::timeout(10)->withOptions(['allow_redirects' => false]);
        $response = $client->head($url);

        return $response->status() === 405 ? $client->get($url) : $response;
    }

    private function resolveRedirect(string $url, string $location): string
    {
        $location = trim($location);
        $base = parse_url($url);

        if (str_starts_with($location, '//')) {
            return ($base['scheme'] ?? 'https') . ':' . $location;
        }

        if (parse_url($location, PHP_URL_SCHEME)) {
            return $location;
        }

        $scheme = $base['scheme'] ?? 'https';
        $host = $base['host'] ?? '';
        $port = isset($base['port']) ? ':' . $base['port'] : '';

        if (str_starts_with($location, '/')) {
            return "{$scheme}://{$host}{$port}{$location}";
        }

        $path = $base['path'] ?? '/';
        $directory = preg_replace('#/[^/]*$#', '/', $path) ?: '/';

        return "{$scheme}://{$host}{$port}{$directory}{$location}";
    }

    private function normalizeUrl(string $url): string
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $port = isset($parts['port']) ? ':' . $parts['port'] : '';
        if (($scheme === 'https' && $port === ':443') || ($scheme === 'http' && $port === ':80')) {
            $port = '';
        }

        $path = $parts['path'] ?? '/';
        $path = $path === '' ? '/' : $path;
        $query = isset($parts['query']) ? '?' . $parts['query'] : '';

        return "{$scheme}://{$host}{$port}{$path}{$query}";
    }

    /**
     * @return array{ok: false, status: int|null, final_url: string, message: string}
     */
    private function failure(?int $status, string $url, string $message): array
    {
        return [
            'ok' => false,
            'status' => $status,
            'final_url' => $url,
            'message' => $message,
        ];
    }
}
