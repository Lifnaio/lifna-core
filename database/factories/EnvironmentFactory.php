<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Site;
use Illuminate\Database\Eloquent\Factories\Factory;

class EnvironmentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'site_id' => Site::factory(),
            'name' => 'main',
            'slug' => 'main',
            'type' => 'production',
            'branch' => 'main',
            'url' => 'https://test-site.lifna.io',
            'status' => 'active',
            'is_primary' => false,
            'php_version' => config('lifna.default_php_version', '8.4'),
            'health_ok' => true,
        ];
    }
}
