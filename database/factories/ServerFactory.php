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

    public function revoked(): static
    {
        return $this->state(['status' => 'revoked', 'revoked_at' => now()]);
    }
}
