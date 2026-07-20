<?php

namespace App\Console\Commands;

use App\Models\Environment;
use App\Services\TraefikRouter;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

class CleanupTenantsCommand extends Command
{
    protected $signature = 'lifna:cleanup-tenants {--dry-run : Show what would be removed without deleting containers or volumes}';

    protected $description = 'Remove stale tenant Docker containers/volumes and regenerate Traefik routes';

    public function handle(TraefikRouter $router): int
    {
        $expected = Environment::query()
            ->whereNotIn('status', ['deleted', 'deleting'])
            ->whereNotNull('server_path')
            ->whereHas('site', fn ($query) => $query->whereNotIn('status', ['deleted', 'deleting']))
            ->with('site')
            ->get()
            ->map(fn (Environment $env): string => 'lifna-' . $env->site->slug . '-' . $env->slug)
            ->all();
        $activeSites = \App\Models\Site::query()
            ->whereNotIn('status', ['deleted', 'deleting'])
            ->pluck('slug')
            ->all();

        $containers = $this->docker([
            'ps', '-a',
            '--filter', 'label=lifna.site',
            '--format', '{{.Names}}\t{{.Label "lifna.site"}}\t{{.Label "lifna.environment"}}\t{{.Label "lifna.role"}}',
        ]);

        foreach ($containers as $row) {
            [$container, $siteSlug, $environmentSlug] = array_pad(explode("\t", (string) $row), 4, '');
            $staleEnvironment = $environmentSlug !== '' && ! in_array($container, $expected, true);
            $staleSidecar = $environmentSlug === '' && ! in_array($siteSlug, $activeSites, true);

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
            $container = substr((string) $volume, 0, -5);
            if (in_array($container, $expected, true)) {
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

    private function activeSidecarVolume(string $volume, array $activeSites): bool
    {
        foreach ($activeSites as $site) {
            if ($volume === 'lifna-' . $site . '-db-data') {
                return true;
            }
        }

        return false;
    }

    private function docker(array $args): array
    {
        $process = new Process(array_merge([config('lifna.docker.binary')], $args));
        $process->setTimeout(30);
        $process->run();

        if (! $process->isSuccessful()) {
            return [];
        }

        return array_values(array_filter(explode("\n", trim($process->getOutput()))));
    }

    private function runDocker(array $args): void
    {
        $process = new Process(array_merge([config('lifna.docker.binary')], $args));
        $process->setTimeout(60);
        $process->run();
    }
}
