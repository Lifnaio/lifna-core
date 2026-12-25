<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Models\Server;
use App\Models\ServerBillingPeriod;

class ServerBillingService
{
    /**
     * Closes the server's open billing period when anything it's billed on has changed, and opens a
     * new one at the current price. Resizes, cover changes and removals all split the month this way.
     */
    public function sync(Server $server): void
    {
        $open = ServerBillingPeriod::where('server_id', $server->id)->whereNull('ends_at')->latest('starts_at')->first();

        if (! $server->isBillable()) {
            $open?->update(['ends_at' => now()]);

            return;
        }

        $current = [
            'user_id' => $server->user_id,
            'monthly_cost_minor' => $server->monthly_cost_minor,
            'cost_currency' => strtoupper($server->cost_currency ?? 'EUR'),
            'server_type' => $server->provider_server_type,
            'cost_passed_through' => $server->costIsPassedThrough(),
            'cover_enabled' => (bool) $server->cover_enabled,
            'cover_partner_cost_pence' => $server->cover_partner_cost_pence,
        ];

        if ($open !== null) {
            $unchanged = array_filter($current, fn (mixed $value, string $key): bool => $open->{$key} !== $value, ARRAY_FILTER_USE_BOTH) === [];
            if ($unchanged) {
                // Neither changes the price, so the period carries on.
                $open->fill(['server_name' => $server->name, 'workspace_id' => $server->workspace_id]);
                if ($open->isDirty()) {
                    $open->save();
                }

                return;
            }
            $open->update(['ends_at' => now()]);
        }

        ServerBillingPeriod::create([...$current, 'server_id' => $server->id, 'workspace_id' => $server->workspace_id, 'server_name' => $server->name, 'starts_at' => now()]);
    }

    public function stop(Server $server): void
    {
        ServerBillingPeriod::where('server_id', $server->id)->whereNull('ends_at')->update(['ends_at' => now()]);
    }
}
