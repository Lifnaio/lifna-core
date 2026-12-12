<?php

namespace App\Console\Commands;

use App\Models\Server;
use Illuminate\Console\Command;

class ListPodsCommand extends Command
{
    protected $signature = 'lifna:pod-list';

    protected $description = 'List Pod servers with status, provider and last heartbeat';

    public function handle(): int
    {
        $rows = Server::where('provider', '!=', 'local')->orderBy('id')->get()->map(fn (Server $s): array => [
            $s->slug,
            $s->status,
            $s->pool,
            $s->provider . ($s->provider_server_id ? " #{$s->provider_server_id}" : ''),
            $s->public_ipv4 ?? '',
            $s->pod_version ?? '',
            $s->last_heartbeat_at?->diffForHumans() ?? 'never',
        ]);
        $this->table(['Slug', 'Status', 'Pool', 'Provider', 'IPv4', 'Agent', 'Last heartbeat'], $rows->all());

        return self::SUCCESS;
    }
}
