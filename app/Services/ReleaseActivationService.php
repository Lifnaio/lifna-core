<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ReleaseArtifactException;
use App\Models\Environment;
use App\Models\Release;
use App\Models\Site;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

/**
 * The artifact half of a deploy: find or build the release for a commit, then put
 * a verified copy of it live. Drush, health checks and bookkeeping stay in DeploymentService.
 */
class ReleaseActivationService
{
    public function __construct(
        private readonly ReleaseBuilder $builder,
        private readonly ReleaseArtifactService $artifacts,
        private readonly SiteProvisioningService $provisioner,
    ) {}

    /**
     * @param  callable(string): void  $log
     */
    public function releaseFor(Site $site, Environment $env, string $branch, ?string $commit, callable $log): Release
    {
        $target = $this->builder->resolveCommit($site, $commit !== null && preg_match('/^[0-9a-f]{40}$/i', $commit) === 1 ? $commit : $branch);

        $buildCommands = $env->hasCustomBuildCommands() ? $env->build_commands : null;
        $existing = $this->reusableRelease($site, $target, $env->type, $buildCommands, $env->phpVersion());
        if ($existing instanceof Release) {
            $log("Reusing release {$existing->uid} built from {$target}.");

            return $existing;
        }

        $log("Building release from {$target}...");
        $release = $this->builder->build($site, $target, $branch, $env->type, buildCommands: $buildCommands, phpVersion: $env->phpVersion());
        $log("Built release {$release->uid}.");

        return $release;
    }

    /** @return array{success: bool, output: string} */
    public function activate(Release $release, Environment $env): array
    {
        $dir = rtrim(config()->string('lifna.releases.build.workspace_path', storage_path('app/release-builds/exports')), '/') . '/activate-' . Str::random(12);

        try {
            $archive = $this->artifacts->fetchVerified($release, $env, $dir);
            $result = $this->provisioner->activateRelease($env, $archive);

            return ['success' => $result['success'], 'output' => (string) $result['output']];
        } catch (ReleaseArtifactException $e) {
            return ['success' => false, 'output' => $e->getMessage()];
        } finally {
            File::deleteDirectory($dir);
        }
    }

    /** A release is only reused when it was built the same way, on the same PHP, as this environment would build it. */
    private function reusableRelease(Site $site, string $commit, ?string $environmentType, ?string $buildCommands, string $phpVersion): ?Release
    {
        $fingerprint = $buildCommands === null ? null : 'sha256:' . hash('sha256', $buildCommands);

        return $site->releases()
            ->where('source_commit', $commit)
            ->where('status', 'published')
            ->latest('id')
            ->get()
            ->first(fn (Release $release): bool => ($release->provenance['environment_type'] ?? null) === $environmentType
                && ($release->provenance['build_commands'] ?? null) === $fingerprint
                && ($release->provenance['php_version'] ?? $site->php_version) === $phpVersion);
    }
}
