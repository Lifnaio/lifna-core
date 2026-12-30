<?php

declare(strict_types=1);

namespace App\Services\Infrastructure;

use App\Enums\SizeScheduleStatus;
use App\Jobs\ResizeServerJob;
use App\Models\Server;
use App\Models\User;
use App\Notifications\ServerResizedNotification;
use App\Services\Billing\FeeTerms;
use App\Services\EnvironmentMemoryService;
use App\Services\ServerUsageService;
use Illuminate\Support\Facades\Log;

/**
 * Moves a Lifna-run server to another size at its provider, by hand or automatically when a day of
 * use shows it is short of room. The new size's price replaces the old one once the resize is done.
 */
class ServerResizeService
{
    public function __construct(
        private readonly ServerCatalogue $catalogue,
        private readonly ServerUsageService $usage,
        private readonly EnvironmentMemoryService $memory,
    ) {}

    /**
     * Sizes the server can move to in its region, smallest first, with the current one marked. Sizes
     * with a smaller disk than the server already has are left out, because a disk never shrinks. grows_disk
     * marks a size the server could not come back down from.
     *
     * @return list<array{name: string, label: string, family: string, cores: int, memory_gb: float, disk_gb: int, price_pence: int, current: bool, grows_disk?: bool}>
     *
     * @throws ServerProviderException
     */
    public function sizes(Server $server): array
    {
        $region = (string) $server->provider_location;
        $all = [];
        foreach ($this->catalogue->options($server->provider, FeeTerms::forWorkspace($server->workspace))['sizes'] as $size) {
            if (! isset($size['price_pence'][$region])) {
                continue;
            }
            $all[] = [
                'name' => $size['name'],
                'label' => $size['label'],
                'family' => $size['family'],
                'cores' => $size['cores'],
                'memory_gb' => $size['memory_gb'],
                'disk_gb' => $size['disk_gb'],
                'price_pence' => $size['price_pence'][$region],
                'current' => $size['name'] === $server->provider_server_type,
            ];
        }

        $diskGb = $this->currentDiskGb($server, $all);
        if ($this->catalogue->driver($server->provider)->resizeGrowsDisk()) {
            // The new disk is there straight after a resize, before the agent next reports it.
            $diskGb = max($diskGb, collect($all)->firstWhere('current', true)['disk_gb'] ?? 0);
            $all = array_map(fn (array $size): array => [...$size, 'grows_disk' => $size['disk_gb'] > $diskGb], $all);
        }
        $sizes = array_values(array_filter($all, fn (array $size): bool => $size['current'] || $size['disk_gb'] >= $diskGb));
        usort($sizes, fn (array $a, array $b): int => [$a['price_pence'], $a['memory_gb']] <=> [$b['price_pence'], $b['memory_gb']]);

        return $sizes;
    }

    /**
     * The next size up in the same family, capped at the customer's limit; null at the top.
     *
     * @return array{name: string, label: string, family: string, cores: int, memory_gb: float, disk_gb: int, price_pence: int, current: bool, grows_disk?: bool}|null
     *
     * @throws ServerProviderException
     */
    public function nextSizeUp(Server $server): ?array
    {
        $sizes = $this->sizes($server);
        $current = collect($sizes)->firstWhere('current', true);
        if ($current === null) {
            return null;
        }
        $cap = $server->autoscale_max_server_type !== null ? collect($sizes)->firstWhere('name', $server->autoscale_max_server_type) : null;

        return collect($sizes)
            ->filter(fn (array $size): bool => $size['family'] === $current['family']
                && $size['memory_gb'] > $current['memory_gb']
                && $size['cores'] >= $current['cores']
                && ($cap === null || $size['price_pence'] <= $cap['price_pence']))
            ->sortBy([['memory_gb', 'asc'], ['price_pence', 'asc']])
            ->first();
    }

    /** @throws ServerProviderException */
    public function request(Server $server, string $serverType, bool $automatic = false): void
    {
        if (! $server->canResize()) {
            throw new ServerProviderException("{$server->name} can't be resized right now.");
        }
        if ($serverType === $server->provider_server_type) {
            throw new ServerProviderException("{$server->name} is already that size.");
        }
        if (collect($this->sizes($server))->firstWhere('name', $serverType) === null) {
            throw new ServerProviderException('That size isn\'t available for this server. Pick another.');
        }

        $server->update(['resizing_to' => $serverType, 'resize_started_at' => now(), 'resize_error' => null]);
        Log::info('Server resize requested', ['server' => $server->slug, 'from' => $server->provider_server_type, 'to' => $serverType, 'automatic' => $automatic]);
        ResizeServerJob::dispatch($server, $automatic);
    }

    /** Runs the resize at the provider. Only the queued job calls this. */
    public function perform(Server $server, bool $automatic = false): void
    {
        $target = $server->resizing_to;
        if ($target === null) {
            return;
        }
        $from = (string) $server->provider_server_type;

        try {
            $price = $this->catalogue->quote($server->provider, $target, (string) $server->provider_location, FeeTerms::forWorkspace($server->workspace));
            $cost = $this->catalogue->providerCost($server->provider, $target, (string) $server->provider_location);
            $size = collect($this->catalogue->options($server->provider)['sizes'])->firstWhere('name', $target);
            if (! $this->memory->lowerFor($server, $size['memory_gb'] ?? 0)) {
                throw new ServerProviderException("Lifna couldn't lower how much memory the sites may use to fit {$target}, so it left the server running as it was.");
            }
            $this->catalogue->driver($server->provider)->resizeServer($server, $target);
        } catch (\Throwable $e) {
            $server->update(['resizing_to' => null, 'resize_started_at' => null, 'resize_error' => mb_substr($e->getMessage(), 0, 500)]);
            Log::error('Server resize failed', ['server' => $server->slug, 'to' => $target, 'error' => $e->getMessage()]);
            if ($automatic) {
                $this->owner($server)?->notify(new ServerResizedNotification($server, $from, $target, $e->getMessage()));
            }

            return;
        }

        $server->update([
            'provider_server_type' => $target,
            'monthly_price_pence' => $price ?? $server->monthly_price_pence,
            // Updating the cost closes the billing period at the old size, so the month is pro-rated.
            'monthly_cost_minor' => $cost['minor'] ?? $server->monthly_cost_minor,
            'cost_currency' => $cost['currency'] ?? $server->cost_currency,
            'resizing_to' => null,
            'resize_started_at' => null,
            'last_resized_at' => now(),
        ]);
        Log::info('Server resized', ['server' => $server->slug, 'from' => $from, 'to' => $target, 'price_pence' => $server->monthly_price_pence]);
        if ($automatic) {
            $this->owner($server)?->notify(new ServerResizedNotification($server, $from, $target));
        }
    }

    /** The job died without an answer, so the provider may or may not have changed the size. */
    public function abandon(Server $server): void
    {
        if (! $server->isResizing()) {
            return;
        }
        Log::error('Server resize was interrupted', ['server' => $server->slug, 'to' => $server->resizing_to]);
        $server->update(['resizing_to' => null, 'resize_started_at' => null, 'resize_error' => 'The resize was interrupted, so Lifna can\'t tell if it finished. Check that the sites load, then contact support.']);
    }

    /**
     * Steps every opted-in server up one size when the current hour (UTC) is its window and a day of
     * use shows it is short of memory or CPU. Returns the servers it started resizing.
     *
     * @return list<string>
     */
    public function autoscale(): array
    {
        $started = [];
        $servers = Server::where('autoscale_enabled', true)
            ->where('autoscale_window_hour', now()->utc()->hour)
            ->whereNull('resizing_to')
            // A step up in the middle of a planned busy spell would leave the server unable to come back down by itself.
            ->whereDoesntHave('sizeSchedules', fn ($query) => $query->whereIn('status', SizeScheduleStatus::underWay()))
            ->get();

        foreach ($servers as $server) {
            // Give a resized server a day of fresh samples before judging it again.
            if (! $server->canResize()) {
                continue;
            }
            if ($server->last_resized_at?->gt(now()->subDay())) {
                continue;
            }
            $reason = $this->usage->pressure($server);
            if ($reason === null) {
                continue;
            }
            try {
                $next = $this->nextSizeUp($server);
                if ($next === null) {
                    Log::info('Server needs more room but is at its auto resize limit', ['server' => $server->slug, 'reason' => $reason]);

                    continue;
                }
                $this->request($server, $next['name'], automatic: true);
                $started[] = $server->slug;
            } catch (ServerProviderException $e) {
                Log::warning('Auto resize skipped', ['server' => $server->slug, 'error' => $e->getMessage()]);
            }
        }

        return $started;
    }

    /** @param  list<array{name: string, disk_gb: int, current: bool}>  $sizes */
    private function currentDiskGb(Server $server, array $sizes): int
    {
        $diskBytes = $server->capacity['disk_bytes'] ?? null;
        if (is_numeric($diskBytes) && (float) $diskBytes > 0) {
            // The filesystem is a little smaller than the disk, so round down to whole gigabytes.
            return (int) floor((float) $diskBytes / 1024 ** 3);
        }
        foreach ($sizes as $size) {
            if ($size['current']) {
                return $size['disk_gb'];
            }
        }

        return 0;
    }

    private function owner(Server $server): ?User
    {
        return $server->user ?? $server->agency?->owner;
    }
}
