<?php

namespace App\Console\Commands;

use App\Models\Server;
use App\Services\Infrastructure\PodHostService;
use App\Services\Infrastructure\ServerProviderException;
use Illuminate\Console\Command;

class DestroyPodHostCommand extends Command
{
    protected $signature = 'lifna:pod-destroy {slug : Server slug} {--force : Skip the confirmation prompt}';

    protected $description = 'Revoke a Pod and delete its server at the provider (refuses while it hosts environments)';

    public function handle(PodHostService $hosts): int
    {
        $server = Server::where('slug', $this->argument('slug'))->first();
        if (! $server instanceof Server || $server->isLocal()) {
            $this->error('No Pod server with that slug.');

            return self::FAILURE;
        }
        if (! $this->option('force') && ! $this->confirm("Delete {$server->slug} at {$server->provider}? Data on it is lost.")) {
            return self::FAILURE;
        }

        try {
            $hosts->destroy($server);
        } catch (ServerProviderException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Destroyed {$server->slug}.");

        return self::SUCCESS;
    }
}
