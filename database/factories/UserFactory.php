<?php

declare(strict_types=1);

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

class UserFactory extends Factory
{
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => Hash::make('password'),
            'remember_token' => Str::random(10),
            'account_type' => 'customer',
            'terms_accepted_at' => now(),
            'terms_version' => config('lifna.legal.terms_version'),
            'privacy_accepted_at' => now(),
            'two_factor_secret' => app(Google2FA::class)->generateSecretKey(32),
            'two_factor_recovery_codes' => ['aaaaa-11111', 'bbbbb-22222'],
            'two_factor_confirmed_at' => now(),
        ];
    }

    public function withoutTwoFactor(): static
    {
        return $this->state(fn (): array => [
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ]);
    }
}
