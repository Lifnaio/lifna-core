<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Release;
use App\Models\Site;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Release> */
class ReleaseFactory extends Factory
{
    protected $model = Release::class;

    public function definition(): array
    {
        return [
            'site_id' => Site::factory(),
            'source_repository' => 'https://github.com/example/site.git',
            'source_commit' => fake()->sha1(),
            'source_ref' => 'main',
            'status' => 'published',
            'storage_disk' => 'releases',
            'built_at' => now(),
            'published_at' => now(),
        ];
    }
}
