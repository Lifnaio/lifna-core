<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Models\Server;
use App\Services\Infrastructure\ServerCatalogue;
use App\Services\Infrastructure\ServerProviderException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;

/**
 * Prices servers that Lifna created for its own pool and later handed to a customer. Only orders
 * and resizes record what a server costs, so these stay off the invoice until it is filled in.
 */
class ServerCostRecorder
{
    public function __construct(private readonly ServerCatalogue $catalogue) {}

    /** @return Builder<Server> */
    public function unpriced(): Builder
    {
        return Server::query()
            ->whereNotNull('user_id')
            ->whereNull('monthly_cost_minor')
            ->whereNotNull('provider_server_id')
            ->whereIn('provider', array_keys(ServerCatalogue::PROVIDERS))
            ->where('status', '!=', 'revoked')
            ->whereNull('revoked_at');
    }

    /**
     * What the server's current size costs at its provider, and what its owner would pay Lifna for it.
     *
     * @return array{minor: int, currency: string, price_pence: int}
     *
     * @throws ServerProviderException
     */
    public function quote(Server $server): array
    {
        if ($server->isResizing()) {
            throw new ServerProviderException('It is being resized, which records the new price by itself.');
        }
        $size = (string) $server->provider_server_type;
        $region = (string) $server->provider_location;
        $cost = $this->catalogue->providerCost($server->provider, $size, $region);
        $price = $this->catalogue->quote($server->provider, $size, $region, FeeTerms::forWorkspace($server->workspace, $server->user));
        if ($cost === null || $price === null || $cost['minor'] <= 0) {
            throw new ServerProviderException(sprintf('%s has no current price for %s in %s.', $server->providerLabel(), $size ?: 'an unknown size', $region ?: 'an unknown region'));
        }

        return [...$cost, 'price_pence' => $price];
    }

    /** @param  array{minor: int, currency: string, price_pence: int}  $quote */
    public function record(Server $server, array $quote): void
    {
        // Saving the cost opens the server's billing period today, so earlier days are never charged.
        $server->update([
            'monthly_cost_minor' => $quote['minor'],
            'cost_currency' => $quote['currency'],
            'monthly_price_pence' => $quote['price_pence'],
        ]);
        Log::info('Server cost recorded', ['server' => $server->slug, ...$quote]);
    }
}
