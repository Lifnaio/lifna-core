<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pins a runner tag to the digest it points at on the registry right now. Pods only pull a tag
 * they don't have, so a digest is what makes them fetch a rebuilt runner. The publish workflow
 * only pushes images that passed its PHP checks, so whatever the tag points at is safe to use.
 *
 * A rollout freezes its targets first, so every environment gets the same build even if the tag
 * moves halfway through, and a tag whose digest can't be looked up stops the rollout.
 */
class RunnerImageResolver
{
    /** @var array<string, string> tag reference => digest-pinned reference */
    private array $frozen = [];

    /** @var array<string, string> PHP minor => minimum patched version for this rollout */
    private array $minimumPhp = [];

    private const array MANIFEST_TYPES = [
        'application/vnd.oci.image.index.v1+json',
        'application/vnd.docker.distribution.manifest.list.v2+json',
        'application/vnd.oci.image.manifest.v1+json',
        'application/vnd.docker.distribution.manifest.v2+json',
    ];

    public function resolve(string $image): string
    {
        if (isset($this->frozen[$image])) {
            return $this->frozen[$image];
        }
        if (str_contains($image, '@sha256:') || ! config()->boolean('lifna.docker.resolve_runner_digests', true)) {
            return $image;
        }

        if (preg_match('#^ghcr\.io/([a-z0-9._/-]+):([A-Za-z0-9._-]+)$#', $image, $m) !== 1) {
            return $image;
        }

        $digest = $this->digestFor($m[1], $m[2]);

        return $digest === null ? $image : "{$image}@{$digest}";
    }

    /**
     * Looks up each tag's digest afresh and holds it until unfreeze(). A tag that is neither
     * pinned already nor on ghcr.io, or whose lookup fails, is returned in failed.
     *
     * @param  list<string>  $images
     * @return array{pinned: array<string, string>, failed: array<string, string>}
     */
    public function freeze(array $images): array
    {
        $pinned = [];
        $failed = [];
        foreach (array_unique($images) as $image) {
            if (preg_match('#@sha256:[a-f0-9]{64}$#', $image) === 1) {
                $pinned[$image] = $image;

                continue;
            }
            if (preg_match('#^ghcr\.io/([a-z0-9._/-]+):([A-Za-z0-9._-]+)$#', $image, $m) !== 1) {
                $failed[$image] = 'only ghcr.io tags or digest references can be pinned';

                continue;
            }
            Cache::forget($this->cacheKey($m[1], $m[2]));
            $digest = $this->digestFor($m[1], $m[2]);
            if ($digest === null) {
                $failed[$image] = 'the registry did not return a digest';

                continue;
            }
            $pinned[$image] = "{$image}@{$digest}";
        }
        $this->frozen = $pinned + $this->frozen;

        return ['pinned' => $pinned, 'failed' => $failed];
    }

    public function unfreeze(): void
    {
        $this->frozen = [];
        $this->minimumPhp = [];
    }

    /** @param  array<string, string>  $versions  e.g. ['8.3' => '8.3.31'] */
    public function requireMinimumPhp(array $versions): void
    {
        $this->minimumPhp = $versions;
    }

    /** The patched PHP release the rollout insists on for a minor version, if any. */
    public function minimumPhpFor(string $minor): ?string
    {
        if (isset($this->minimumPhp[$minor])) {
            return $this->minimumPhp[$minor];
        }

        return self::parseMinimumPhp(config()->string('lifna.docker.runner_minimum_php', ''))[$minor] ?? null;
    }

    /**
     * "8.3.31 8.4.20" or "8.3.31,8.4.20" => ['8.3' => '8.3.31', '8.4' => '8.4.20'].
     *
     * @return array<string, string>
     */
    public static function parseMinimumPhp(string $list): array
    {
        $out = [];
        foreach (preg_split('/[\s,]+/', trim($list)) ?: [] as $version) {
            if (preg_match('/^(\d+\.\d+)\.\d+$/', $version, $m) === 1) {
                $out[$m[1]] = $version;
            }
        }

        return $out;
    }

    public function forgetConfiguredDigests(): void
    {
        $images = [config('lifna.docker.runner_image'), ...array_values((array) config('lifna.docker.runner_images', []))];
        foreach ($images as $image) {
            if (is_string($image) && preg_match('#^ghcr\.io/([a-z0-9._/-]+):([A-Za-z0-9._-]+)$#', $image, $m) === 1) {
                Cache::forget($this->cacheKey($m[1], $m[2]));
            }
        }
    }

    private function digestFor(string $repository, string $tag): ?string
    {
        $key = $this->cacheKey($repository, $tag);
        $cached = Cache::get($key);
        if (is_string($cached)) {
            return $cached;
        }

        try {
            $token = Http::timeout(10)->get('https://ghcr.io/token', ['scope' => "repository:{$repository}:pull"])->json('token');
            $response = Http::timeout(10)
                ->withToken(is_string($token) ? $token : '')
                ->accept(implode(', ', self::MANIFEST_TYPES))
                ->head("https://ghcr.io/v2/{$repository}/manifests/{$tag}");
            $digest = $response->header('Docker-Content-Digest');
        } catch (Throwable $e) {
            Log::warning("Could not look up the digest of ghcr.io/{$repository}:{$tag}: {$e->getMessage()}");

            return null;
        }

        if (! $response->successful() || preg_match('/^sha256:[a-f0-9]{64}$/', $digest) !== 1) {
            // Falling back to the tag keeps sites deployable; v0.3.1+ agents pull tags before recreating.
            Log::warning("Could not look up the digest of ghcr.io/{$repository}:{$tag} (HTTP {$response->status()}).");

            return null;
        }

        // Short enough that a fresh publish is picked up within minutes, long enough that one
        // rollout pins every environment to the same build.
        Cache::put($key, $digest, now()->addMinutes(10));

        return $digest;
    }

    private function cacheKey(string $repository, string $tag): string
    {
        return "lifna.runner_digest.{$repository}:{$tag}";
    }
}
