<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Server;
use App\Services\Billing\Money;
use App\Services\Billing\ServerCostRecorder;
use App\Services\Infrastructure\ServerProviderException;
use Illuminate\Console\Command;

class RecordServerCostsCommand extends Command
{
    protected $signature = 'lifna:servers:record-costs
        {server?* : Slugs of the servers to price. Without any, every owned server with no price}
        {--apply : Record the prices and start invoicing. Without it, only shows them}';

    protected $description = 'Record the provider\'s price for owned servers that have none, so they are invoiced from today';

    public function handle(ServerCostRecorder $recorder): int
    {
        $slugs = array_values(array_filter((array) $this->argument('server'), is_string(...)));
        $servers = $recorder->unpriced()
            ->when($slugs !== [], fn ($query) => $query->whereIn('slug', $slugs))
            ->with(['user', 'workspace'])
            ->orderBy('name')
            ->get();

        $failed = false;
        foreach (array_diff($slugs, $servers->map(fn (Server $server): string => $server->slug)->all()) as $slug) {
            $failed = true;
            $this->warn("{$slug}: not an owned server with a missing price.");
        }
        if ($servers->isEmpty()) {
            $this->info('No servers to price.');

            return $failed ? self::FAILURE : self::SUCCESS;
        }

        $apply = (bool) $this->option('apply');
        foreach ($servers as $server) {
            $label = "{$server->name} ({$server->slug}, owned by {$server->user?->email})";
            try {
                $quote = $recorder->quote($server);
            } catch (ServerProviderException $e) {
                $failed = true;
                $this->warn("{$label}: {$e->getMessage()}");

                continue;
            }
            if ($apply) {
                $recorder->record($server, $quote);
            }
            $this->line(sprintf(
                '%s: %s in %s costs %s %s a month at %s. %s about %s a month from today.',
                $label,
                $server->provider_server_type,
                $server->provider_location,
                number_format($quote['minor'] / 100, 2),
                $quote['currency'],
                $server->providerLabel(),
                $apply ? 'Now invoiced at' : 'Would be invoiced at',
                Money::full($quote['price_pence']),
            ));
        }

        if (! $apply) {
            $this->comment('Nothing changed. Run again with --apply to record the prices and start invoicing.');
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
