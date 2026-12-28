<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Site;
use App\Models\SiteFavicon;
use App\Services\Uptime\OutboundUrlGuard;
use DOMDocument;
use DOMElement;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils;
use GuzzleHttp\RequestOptions;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Finds the icon a live site shows in browser tabs. The page and the icon come from the customer's site, so
 * every address goes through OutboundUrlGuard, downloads are capped, and the type is read from the bytes.
 */
class SiteFaviconService
{
    /** The most stored for one site, since icons are sent inside the sites list page. */
    public const int MAX_ICON_BYTES = 65_536;

    public const int MAX_DOWNLOAD_BYTES = 1_048_576;

    private const int MAX_SHRINKABLE_PIXELS = 4_194_304;

    private const int MAX_PAGE_BYTES = 3_145_728;

    private const int TIMEOUT_SECONDS = 10;

    private const int MAX_REDIRECTS = 4;

    private const int MAX_CANDIDATES = 6;

    // The card shows the icon at 28px, so this stays sharp on high-density screens.
    private const int IDEAL_SIZE = 56;

    public function __construct(private readonly OutboundUrlGuard $guard) {}

    /** @return Collection<int, Site> */
    public function due(): Collection
    {
        return Site::query()
            ->with(['domains', 'favicon:id,site_id,page_url,checked_at'])
            ->where('status', 'active')
            ->whereNotIn('billing_status', ['suspended', 'cancelled'])
            ->whereHas('environments', fn ($query) => $query->where('type', 'production')->where('status', 'active'))
            ->get()
            ->filter(function (Site $site): bool {
                $favicon = $site->favicon;
                if (! $favicon instanceof SiteFavicon) {
                    return true;
                }
                if ($favicon->page_url !== $this->pageUrl($site)) {
                    return true;
                }
                if ($favicon->checked_at->lt(now()->subDay())) {
                    return true;
                }

                return $site->last_deploy_at !== null && $favicon->checked_at->lte($site->last_deploy_at);
            })
            ->values();
    }

    public function refresh(Site $site): void
    {
        $url = $this->pageUrl($site);
        $checked = ['page_url' => $url, 'checked_at' => now()];
        $page = $this->fetch($url, self::MAX_PAGE_BYTES);
        if ($page === null) {
            // A site that is down or restricted hasn't lost its icon, so the last one stays.
            $site->favicon()->updateOrCreate([], $checked);

            return;
        }

        $icon = ['mime' => null, 'data' => null];
        foreach ($this->candidates($page['body'], $page['url']) as $candidate) {
            $image = $this->fetch($candidate, self::MAX_DOWNLOAD_BYTES);
            $bytes = $image === null ? null : $this->smallEnough($image['body']);
            $mime = $bytes === null ? null : $this->imageType($bytes);
            if ($bytes !== null && $mime !== null) {
                $icon = ['mime' => $mime, 'data' => base64_encode($bytes)];
                break;
            }
        }
        $site->favicon()->updateOrCreate([], $checked + $icon);
    }

    private function pageUrl(Site $site): string
    {
        return rtrim((string) $site->main_url, '/') . '/';
    }

    /**
     * The page's icons, best fit for the card first, ending with the address browsers try by default.
     *
     * @return list<string>
     */
    private function candidates(string $html, string $pageUrl): array
    {
        $base = new Uri($pageUrl);
        $found = [];
        if (trim($html) !== '') {
            $document = new DOMDocument;
            @$document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            foreach ($document->getElementsByTagName('base') as $element) {
                $base = $this->resolve($base, $element->getAttribute('href')) ?? $base;
                break;
            }
            foreach ($document->getElementsByTagName('link') as $link) {
                $rel = preg_split('/\s+/', strtolower(trim($link->getAttribute('rel')))) ?: [];
                if (array_intersect($rel, ['icon', 'apple-touch-icon', 'apple-touch-icon-precomposed']) === []) {
                    continue;
                }
                $address = $this->resolve($base, $link->getAttribute('href'));
                if ($address instanceof Uri) {
                    $found[] = ['url' => (string) $address, 'score' => $this->score($link, $rel)];
                }
            }
        }
        usort($found, fn (array $a, array $b): int => $a['score'] <=> $b['score']);
        $urls = array_slice(array_values(array_unique(array_column($found, 'url'))), 0, self::MAX_CANDIDATES - 1);
        $default = $this->resolve(new Uri($pageUrl), '/favicon.ico');

        return array_values(array_unique($default instanceof Uri ? [...$urls, (string) $default] : $urls));
    }

    private function resolve(Uri $base, string $href): ?Uri
    {
        $href = trim($href);
        if ($href === '') {
            return null;
        }
        try {
            $address = UriResolver::resolve($base, new Uri($href));
        } catch (Throwable) {
            return null;
        }

        return in_array($address->getScheme(), ['http', 'https'], true) ? new Uri((string) $address->withFragment('')) : null;
    }

    /**
     * Lower is better: a vector, then sizes big enough to stay sharp (smallest first), then icons that don't
     * say their size, then ones that would look soft (biggest first).
     *
     * @param  list<string>  $rel
     */
    private function score(DOMElement $link, array $rel): int
    {
        $path = strtolower((string) parse_url($link->getAttribute('href'), PHP_URL_PATH));
        if (str_contains(strtolower($link->getAttribute('type')), 'svg') || str_ends_with($path, '.svg')) {
            return 0;
        }
        preg_match_all('/(\d{1,4})x\d{1,4}/i', $link->getAttribute('sizes'), $matches);
        $size = $matches[1] === [] ? 0 : max(array_map(intval(...), $matches[1]));
        if ($size === 0 && ! in_array('icon', $rel, true)) {
            $size = 180;
        }

        return match (true) {
            $size >= self::IDEAL_SIZE => $size,
            $size === 0 => 10_000,
            default => 20_000 - $size,
        };
    }

    /** Some sites use a full-size picture as their icon. It is redrawn at card size, or passed over if it can't be. */
    private function smallEnough(string $bytes): ?string
    {
        if (strlen($bytes) <= self::MAX_ICON_BYTES) {
            return $bytes;
        }
        $size = function_exists('imagecreatefromstring') ? @getimagesizefromstring($bytes) : false;
        // The size is read from the header first: a small file can unpack into a picture that fills the memory.
        if ($size === false || $size[0] < 1 || $size[1] < 1 || $size[0] * $size[1] > self::MAX_SHRINKABLE_PIXELS) {
            return null;
        }
        $picture = @imagecreatefromstring($bytes);
        if ($picture === false) {
            return null;
        }
        $scale = min(1, self::IDEAL_SIZE * 2 / max($size[0], $size[1]));
        $width = max(1, (int) round($size[0] * $scale));
        $height = max(1, (int) round($size[1] * $scale));
        $small = imagecreatetruecolor($width, $height);
        imagealphablending($small, false);
        imagesavealpha($small, true);
        imagecopyresampled($small, $picture, 0, 0, 0, 0, $width, $height, $size[0], $size[1]);
        ob_start();
        imagepng($small);
        $png = (string) ob_get_clean();

        return $png !== '' && strlen($png) <= self::MAX_ICON_BYTES ? $png : null;
    }

    /** The type from the file's own bytes: a missing icon is often an HTML page, and headers can say anything. */
    private function imageType(string $bytes): ?string
    {
        return match (true) {
            str_starts_with($bytes, "\x89PNG\r\n\x1a\n") => 'image/png',
            str_starts_with($bytes, "\x00\x00\x01\x00") => 'image/x-icon',
            str_starts_with($bytes, "\xff\xd8\xff") => 'image/jpeg',
            str_starts_with($bytes, 'GIF87a'), str_starts_with($bytes, 'GIF89a') => 'image/gif',
            str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP' => 'image/webp',
            preg_match('/^(?:\xEF\xBB\xBF)?\s*(?:<\?xml[^>]*>\s*)?(?:<!--.*?-->\s*)*(?:<!DOCTYPE svg[^>]*>\s*)?(?:<!--.*?-->\s*)*<svg[\s>]/is', $bytes) === 1 => 'image/svg+xml',
            default => null,
        };
    }

    /**
     * Redirects are followed by hand so every hop is checked and pinned like the first one.
     *
     * @return array{url: string, body: string}|null
     */
    private function fetch(string $url, int $maxBytes): ?array
    {
        try {
            for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
                $target = $this->guard->check($url);
                $response = Http::timeout(self::TIMEOUT_SECONDS)
                    ->withUserAgent('Lifna site icon check')
                    ->withOptions([
                        RequestOptions::ALLOW_REDIRECTS => false,
                        RequestOptions::SINK => $this->cappedSink($maxBytes),
                        'curl' => $target->curlOptions(),
                    ])
                    ->get($target->url);
                if ($response->redirect() && $response->header('Location') !== '') {
                    $next = $this->resolve(new Uri($url), $response->header('Location'));
                    if (! $next instanceof Uri) {
                        return null;
                    }
                    $url = (string) $next;

                    continue;
                }

                return $this->accepted($response, $url, $maxBytes);
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    /** @return array{url: string, body: string}|null */
    private function accepted(Response $response, string $url, int $maxBytes): ?array
    {
        $body = $response->successful() ? $response->body() : '';

        return $body !== '' && strlen($body) <= $maxBytes ? ['url' => $url, 'body' => $body] : null;
    }

    /** Refuses bytes past the cap, which makes curl drop the download instead of filling the worker's memory. */
    private function cappedSink(int $maxBytes): FnStream
    {
        $buffer = Utils::streamFor('');
        $written = 0;

        return FnStream::decorate($buffer, [
            'write' => function (string $chunk) use ($buffer, $maxBytes, &$written): int {
                $written += strlen($chunk);

                return $written > $maxBytes ? 0 : $buffer->write($chunk);
            },
        ]);
    }
}
