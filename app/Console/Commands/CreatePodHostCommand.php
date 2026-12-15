<?php

namespace App\Console\Commands;

use App\Models\Agency;
use App\Services\Infrastructure\PodHostService;
use App\Services\Infrastructure\ServerProviderException;
use Illuminate\Console\Command;

class CreatePodHostCommand extends Command
{
    protected $signature = 'lifna:pod-create {name : Display name} {--provider=hetzner : Infrastructure provider} {--pool=shared : production, preview, build, shared or dedicated} {--type= : Provider server type, e.g. cx33} {--location= : Provider location, e.g. fsn1} {--agency= : Owning agency id for a customer Pod}';

    protected $description = 'Create a Pod server at a provider; it installs the agent and enrols itself on first boot';

    public function handle(PodHostService $hosts): int
    {
        $agencyId = $this->option('agency');
        if ($agencyId !== null && ! Agency::whereKey((int) $agencyId)->exists()) {
            $this->error("Agency {$agencyId} does not exist.");

            return self::FAILURE;
        }

        $options = array_filter([
            'server_type' => is_string($this->option('type')) ? $this->option('type') : null,
            'location' => is_string($this->option('location')) ? $this->option('location') : null,
        ]);

        try {
            $server = $hosts->create((string) $this->option('provider'), (string) $this->argument('name'), (string) $this->option('pool'), $agencyId !== null ? (int) $agencyId : null, $options);
        } catch (ServerProviderException|\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Created {$server->slug} at {$server->provider} (id {$server->provider_server_id}, {$server->provider_server_type} in {$server->provider_location}, {$server->public_ipv4}).");
        $this->line('It enrols itself within a few minutes of booting; watch for status "active" with lifna:pod-list.');

        return self::SUCCESS;
    }
}
