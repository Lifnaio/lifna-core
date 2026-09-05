<?php

namespace Database\Factories;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class SiteFactory extends Factory
{
    public function definition(): array
    {
        $name = fake()->words(3, true);
        $slug = Str::slug($name) . '-' . Str::random(4);

        return [
            'user_id' => User::factory(),
            'name' => ucwords($name),
            'slug' => $slug,
            'type' => 'new',
            'status' => 'active',
            'billing_status' => 'free',
            'git_default_branch' => 'main',
            'git_develop_branch' => 'develop',
            'auto_security_updates' => true,
            'pilot_security_updates_enabled' => true,
            'php_version' => config('lifna.default_php_version', '8.4'),
            'db_driver' => 'mariadb',
            'email_sending_enabled' => true,
            'hide_from_search_engines' => false,
            'access_allowed_ips' => null,
            'trial_ends_at' => now()->addDays(60),
            'preview_env_count' => 0,
        ];
    }
}
