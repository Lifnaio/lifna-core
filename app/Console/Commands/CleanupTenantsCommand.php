<?php

namespace App\Console\Commands;

use App\Models\Environment;
use App\Models\Site;
use App\Services\LocalDocker;
use App\Services\TraefikRouter;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

class CleanupTenantsCommand extends Command
{
    protected $signature = 'lifna:cleanup-tenants {--dry-run : Show what would be removed without deleting containers or volumes}';

    protected $description = 'Remove stale tenant Docker containers/volumes and regenerate Traefik routes';

    public function handle(TraefikRouter $router): int
    {
        $activeEnvironments = Environment::query()
            ->whereNotIn('status', ['deleted', 'deleting'])
            ->whereNotNull('server_path')
            ->whereHas('site', fn ($query) => $query->whereNotIn('status', ['deleted', 'deleting']))
            ->with('site')
            ->get();
        $expectedContainers = [];
        $expectedVolumes = [];
        foreach ($activeEnvironments as $env) {
            $site = $env->site;
            if (! $site instanceof Site) {
                continue;
            }

            $container = 'lifna-' . $site->slug . '-' . $env->slug;
            $serverPath = (string) $env->server_path;
            $usesLegacyVolume = ! str_contains($serverPath, '-' . $site->id . '-data');

            $expectedContainers[$container] = [
                'site_id' => (string) $site->id,
                'environment_id' => (string) $env->id,
                'uses_legacy_volume' => $usesLegacyVolume,
            ];
            $expectedVolumes[] = $serverPath;
        }
        $activeSites = Site::query()
            ->whereNotIn('status', ['deleted', 'deleting'])
            ->with(['environments' => fn ($query) => $query->withTrashed()->select('id', 'site_id', 'server_path')])
            ->get(['id', 'slug'])
            ->map(fn (Site $site): array => [
                'id' => $site->id,
                'slug' => $site->slug,
                'uses_legacy_volume' => $site->environments->contains(
                    fn ($env): bool => $env instanceof Environment
                        && is_string($env->server_path)
                        && $env->server_path !== ''
                        && ! str_contains($env->server_path, '-' . $site->id . '-data'),
                ),
            ])
            ->all();
        $activeSiteSlugs = array_column($activeSites, 'slug');

        $containers = $this->docker([
            'ps', '-a',
            '--filter', 'label=lifna.site',
            '--format', '{{.Names}}\t{{.Label "lifna.site"}}\t{{.Label "lifna.environment"}}\t{{.Label "lifna.role"}}\t{{.Label "lifna.site_id"}}\t{{.Label "lifna.environment_id"}}',
        ]);

        foreach ($containers as $row) {
            [$container, $siteSlug, $environmentSlug, $role, $siteId, $environmentId] = array_pad(explode("\t", (string) $row), 6, '');
            $expectedContainer = $expectedContainers[$container] ?? null;
            $staleEnvironment = $environmentSlug !== '' && (
                $expectedContainer === null
                || ! $this->containerMatchesExpectedEnvironment($siteId, $environmentId, $expectedContainer)
            );
            $staleSidecar = $environmentSlug === '' && (
                ! in_array($siteSlug, $activeSiteSlugs, true)
                || ! $this->sidecarMatchesActiveSite($siteSlug, $siteId, $activeSites)
            );

            if (! $staleEnvironment && ! $staleSidecar) {
                continue;
            }

            $this->line("Removing stale tenant container: {$container}");
            if (! $this->option('dry-run')) {
                $this->runDocker(['rm', '-f', $container]);
            }
        }

        $volumes = $this->docker(['volume', 'ls', '--format', '{{.Name}}']);
        foreach ($volumes as $volume) {
            if (! str_starts_with((string) $volume, 'lifna-')) {
                continue;
            }
            if (! str_ends_with((string) $volume, '-data')) {
                continue;
            }
            if (in_array($volume, $expectedVolumes, true)) {
                continue;
            }
            if ($this->activeSidecarVolume($volume, $activeSites)) {
                continue;
            }

            $this->line("Removing stale tenant volume: {$volume}");
            if (! $this->option('dry-run')) {
                $this->runDocker(['volume', 'rm', '-f', $volume]);
            }
        }

        if (! $this->option('dry-run')) {
            $router->regenerate();
        }

        return self::SUCCESS;
    }

    /**
     * @param  array{site_id: string, environment_id: string, uses_legacy_volume: bool}  $expectedContainer
     */
    private function containerMatchesExpectedEnvironment(string $siteId, string $environmentId, array $expectedContainer): bool
    {
        if ($siteId === $expectedContainer['site_id'] && $environmentId === $expectedContainer['environment_id']) {
            return true;
        }

        return $siteId === '' && $environmentId === '' && $expectedContainer['uses_legacy_volume'];
    }

    /**
     * @param  array<int, array{id: int, slug: string, uses_legacy_volume: bool}>  $activeSites
     */
    private function sidecarMatchesActiveSite(string $siteSlug, string $siteId, array $activeSites): bool
    {
        foreach ($activeSites as $site) {
            if ($siteSlug !== $site['slug']) {
                continue;
            }

            if ($siteId === (string) $site['id']) {
                return true;
            }

            return $siteId === '' && $site['uses_legacy_volume'];
        }

        return false;
    }

    /**
     * @param  array<int, array{id: int, slug: string, uses_legacy_volume: bool}>  $activeSites
     */
    private function activeSidecarVolume(string $volume, array $activeSites): bool
    {
        foreach ($activeSites as $site) {
            if ($volume === 'lifna-' . $site['slug'] . '-db-' . $site['id'] . '-data') {
                return true;
            }

            if ($site['uses_legacy_volume'] && $volume === 'lifna-' . $site['slug'] . '-db-data') {
                return true;
            }
        }

        return false;
    }

    private function docker(array $args): array
    {
        $process = new Process(array_merge([LocalDocker::binary()], $args));
        $process->setTimeout(30);
        $process->run();

        if (! $process->isSuccessful()) {
            return [];
        }

        return array_values(array_filter(explode("\n", trim($process->getOutput()))));
    }

    private function runDocker(array $args): void
    {
        $process = new Process(array_merge([LocalDocker::binary()], $args));
        $process->setTimeout(60);
        $process->run();
    }
}
