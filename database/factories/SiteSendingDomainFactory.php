<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Site;
use App\Models\SiteSendingDomain;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SiteSendingDomain> */
class SiteSendingDomainFactory extends Factory
{
    public function definition(): array
    {
        return [
            'site_id' => Site::factory(),
            'domain' => 'notifications.' . fake()->unique()->domainName(),
            'region' => 'eu-west-1',
            'resend_domain_id' => fake()->uuid(),
            'status' => 'not_started',
            'dns_records' => [],
        ];
    }

    public function verified(): static
    {
        return $this->state(fn (): array => [
            'status' => 'verified',
            'verified_at' => now(),
        ]);
    }
}
