<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Agency;
use App\Models\ClientTask;
use App\Models\Site;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<ClientTask> */
class ClientTaskFactory extends Factory
{
    protected $model = ClientTask::class;

    public function definition(): array
    {
        return [
            'agency_id' => Agency::factory(),
            'site_id' => Site::factory(),
            'created_by' => User::factory(),
            'title' => fake()->sentence(4),
            'prompt' => fake()->paragraph(),
            'status' => 'current',
            'client_can_approve' => false,
        ];
    }
}
