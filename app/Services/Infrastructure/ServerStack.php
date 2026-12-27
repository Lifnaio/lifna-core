<?php

declare(strict_types=1);

namespace App\Services\Infrastructure;

use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Services\EndOfLifeService;
use Illuminate\Database\Eloquent\Collection;

/** The software a server runs: the machine's own, then what its sites use, with every version in use. */
class ServerStack
{
    public function __construct(private readonly EndOfLifeService $runtimes) {}

    /**
     * @param  Collection<int, Environment>  $environments
     * @return list<array{name: string, versions: list<string>, role: string}>
     */
    public function for(Server $server, Collection $environments, ?string $os): array
    {
        $stack = [];
        if ($os !== null) {
            [$name, $version] = [...explode(' ', $os, 2), null];
            $stack[] = ['name' => (string) $name, 'versions' => array_values(array_filter([$version])), 'role' => 'Operating system'];
        }
        if (! $server->isAwaitingApproval()) {
            $stack[] = ['name' => 'Docker', 'versions' => [], 'role' => 'Runs each site in its own container'];
            if (filled(config('lifna.pod.acme_email'))) {
                $stack[] = $this->fromImage('Traefik', 'lifna.pod.router_image', 'Routing and certificates');
            }
        }
        if ($environments->isEmpty()) {
            return $stack;
        }

        $stack[] = ['name' => 'Apache', 'versions' => [], 'role' => 'Web server'];
        $roles = ['Drupal core' => 'Sites', 'PHP' => 'Runtime', 'MariaDB' => 'Database', 'MySQL' => 'Database', 'Node.js' => 'Front-end builds'];
        $found = [];
        foreach ($environments as $environment) {
            foreach ($this->runtimes->forEnvironment($environment) as $row) {
                if ($row['product'] !== null && $row['version'] !== null) {
                    $found[$row['label']][$row['version']] = true;
                }
            }
        }
        foreach ($roles as $label => $role) {
            if (isset($found[$label])) {
                $versions = array_map(strval(...), array_keys($found[$label]));
                // A site not checked yet only has its configured line, such as 8.4, which 8.4.12 already covers.
                $versions = array_filter($versions, fn (string $version): bool => ! collect($versions)->contains(fn (string $other): bool => str_starts_with($other, $version . '.')));
                usort($versions, fn (string $a, string $b): int => version_compare($b, $a));
                $stack[] = ['name' => $label === 'Drupal core' ? 'Drupal' : $label, 'versions' => $versions, 'role' => $role];
            }
        }

        $sites = $environments->pluck('site')->whereInstanceOf(Site::class);
        if ($sites->contains(fn (Site $site): bool => (bool) $site->redis_enabled)) {
            $stack[] = $this->fromImage('Valkey', 'lifna.redis.image', 'Redis cache');
        }
        if ($sites->contains(fn (Site $site): bool => (bool) $site->meilisearch_enabled)) {
            $stack[] = $this->fromImage('Meilisearch', 'lifna.meilisearch.image', 'Search');
        }
        if ($sites->contains(fn (Site $site): bool => (bool) $site->rabbitmq_enabled)) {
            $stack[] = $this->fromImage('RabbitMQ', 'lifna.rabbitmq.image', 'Queues');
        }

        return $stack;
    }

    /** @return array{name: string, versions: list<string>, role: string} */
    private function fromImage(string $name, string $configKey, string $role): array
    {
        $versions = preg_match('/:v?(\d+(?:\.\d+)*)/', config()->string($configKey), $tag) === 1 ? [$tag[1]] : [];

        return ['name' => $name, 'versions' => $versions, 'role' => $role];
    }
}
