<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class AgencyFactory extends Factory
{
    public function definition(): array
    {
        $name = fake()->company();

        return [
            'owner_id' => User::factory(),
            'name' => $name,
            'slug' => Str::slug($name) . '-' . Str::random(4),
            'email' => fake()->companyEmail(),
            'payout_balance' => 0,
            'discount_status' => 'none',
            'discount_percent' => 0,
            'active' => true,
        ];
    }
}
