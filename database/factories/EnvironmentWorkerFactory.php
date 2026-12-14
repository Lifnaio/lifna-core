<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Environment;
use App\Models\EnvironmentWorker;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<EnvironmentWorker> */
class EnvironmentWorkerFactory extends Factory
{
    public function definition(): array
    {
        return [
            'environment_id' => Environment::factory(),
            'name' => 'Queue worker',
            'type' => 'queue',
            'queues' => ['default'],
            'time_limit' => 60,
            'sleep' => 10,
            'processes' => 1,
            'enabled' => true,
        ];
    }

    public function custom(string $command = 'drush search-api:index'): static
    {
        return $this->state(['name' => 'Indexer', 'type' => 'custom', 'queues' => null, 'command' => $command]);
    }

    public function schedule(string $expression = '*/15 * * * *', string $command = 'drush cron'): static
    {
        return $this->state(['name' => 'Drupal cron', 'type' => 'schedule', 'queues' => null, 'command' => $command, 'schedule' => $expression]);
    }
}
