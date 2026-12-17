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
 */
class RunnerImageResolver
{
    private const array MANIFEST_TYPES = [
        'application/vnd.oci.image.index.v1+json',
        'application/vnd.docker.distribution.manifest.list.v2+json',
        'application/vnd.oci.image.manifest.v1+json',
        'application/vnd.docker.distribution.manifest.v2+json',
    ];

    public function resolve(string $image): string
    {
        if (str_contains($image, '@sha256:') || ! config()->boolean('lifna.docker.resolve_runner_digests', true)) {
            return $image;
        }

        if (preg_match('#^ghcr\.io/([a-z0-9._/-]+):([A-Za-z0-9._-]+)$#', $image, $m) !== 1) {
            return $image;
        }

        $digest = $this->digestFor($m[1], $m[2]);

        return $digest === null ? $image : "{$image}@{$digest}";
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
