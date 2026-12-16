<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Server;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Server> */
class ServerFactory extends Factory
{
    protected $model = Server::class;

    public function definition(): array
    {
        $name = 'pod-' . Str::lower(Str::random(6));

        return [
            'name' => $name,
            'slug' => $name,
            'pool' => 'shared',
            'provider' => 'manual',
            'status' => 'active',
        ];
    }

    public function local(): static
    {
        return $this->state(['name' => 'Control plane host', 'slug' => Server::LOCAL_SLUG, 'provider' => 'local']);
    }

    // A Hetzner server Lifna runs for one customer, billed at the given monthly cost in euro cents.
    public function dedicatedFor(\App\Models\User $user, int $monthlyCostCents = 45240): static
    {
        return $this->state([
            'provider' => 'hetzner',
            'provider_server_id' => (string) fake()->unique()->numberBetween(1000, 999999),
            'provider_server_type' => 'cx42',
            'user_id' => $user->id,
            'monthly_cost_minor' => $monthlyCostCents,
            'cost_currency' => 'EUR',
        ]);
    }

    public function revoked(): static
    {
        return $this->state(['status' => 'revoked', 'revoked_at' => now()]);
    }
}
