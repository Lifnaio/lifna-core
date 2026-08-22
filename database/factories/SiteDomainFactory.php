<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Site;
use App\Models\SiteDomain;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<SiteDomain> */
class SiteDomainFactory extends Factory
{
    public function definition(): array
    {
        return [
            'site_id' => Site::factory(),
            'domain' => fake()->unique()->domainName(),
            'is_primary' => false,
            'verified' => false,
            'domain_status' => 'pending',
            'ssl_status' => 'none',
            'resend_domain_status' => null,
            'resend_dns_records' => null,
        ];
    }
}
