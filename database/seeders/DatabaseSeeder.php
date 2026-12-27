<?php

namespace Database\Seeders;

use App\Models\Agency;
use App\Models\AgencyMembership;
use App\Models\Site;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Create roles
        $roles = ['admin', 'agency', 'customer'];
        foreach ($roles as $role) {
            Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        }

        // Admin user
        $adminPassword = $this->adminPassword();
        $admin = User::firstOrCreate(
            ['email' => config('lifna.admin.email')],
            [
                'name' => 'Platform Admin',
                'password' => Hash::make($adminPassword),
                'account_type' => 'admin',
                'terms_accepted_at' => now(),
                'terms_version' => config('lifna.legal.terms_version'),
                'privacy_accepted_at' => now(),
                'email_verified_at' => now(),
            ],
        );
        $admin->assignRole('admin');

        // The demo accounts below sign in with "password", so they never belong on a live install.
        if (app()->environment('production')) {
            return;
        }

        // Demo customer
        $customer = User::firstOrCreate(
            ['email' => 'demo@example.com'],
            [
                'name' => 'Demo Developer',
                'password' => Hash::make('password'),
                'account_type' => 'customer',
                'terms_accepted_at' => now(),
                'terms_version' => config('lifna.legal.terms_version'),
                'privacy_accepted_at' => now(),
                'email_verified_at' => now(),
            ],
        );
        $customer->assignRole('customer');

        // Demo site for customer
        if ($customer->sites()->count() === 0) {
            $site = Site::create([
                'user_id' => $customer->id,
                'name' => 'Demo Drupal Site',
                'slug' => 'demo-site',
                'type' => 'new',
                'status' => 'active',
                'billing_status' => 'free',
                'trial_ends_at' => now()->addDays(45),
                'auto_security_updates' => true,
                'php_version' => config('lifna.default_php_version'),
            ]);

            // URL via Site accessors so they adapt to the configured LIFNA_DOMAIN
            // (lifna.test:8080 locally, lifna.io in production) — no hardcoded host.
            $site->environments()->createMany([
                [
                    'name' => 'main',
                    'slug' => 'main',
                    'type' => 'production',
                    'branch' => 'main',
                    'url' => $site->main_url,
                    'status' => 'active',
                    'is_primary' => true,
                    'health_ok' => true,
                    'php_version' => config('lifna.default_php_version'),
                ],
                [
                    'name' => 'develop',
                    'slug' => 'develop',
                    'type' => 'development',
                    'branch' => 'develop',
                    'url' => $site->develop_url,
                    'status' => 'active',
                    'php_version' => config('lifna.default_php_version'),
                ],
            ]);
        }

        // Demo agency user
        $agencyUser = User::firstOrCreate(
            ['email' => 'agency@example.com'],
            [
                'name' => 'Demo Agency Owner',
                'password' => Hash::make('password'),
                'account_type' => 'agency',
                'company_name' => 'Demo Agency Ltd',
                'terms_accepted_at' => now(),
                'terms_version' => config('lifna.legal.terms_version'),
                'privacy_accepted_at' => now(),
                'email_verified_at' => now(),
            ],
        );
        $agencyUser->assignRole('agency');

        if (! $agencyUser->ownedAgency) {
            $agency = Agency::create([
                'owner_id' => $agencyUser->id,
                'name' => 'Demo Agency Ltd',
                'slug' => 'demo-agency',
                'email' => 'agency@example.com',
            ]);

            AgencyMembership::create([
                'agency_id' => $agency->id,
                'user_id' => $agencyUser->id,
                'role' => 'owner',
                'joined_at' => now(),
            ]);
        }
    }

    private function adminPassword(): string
    {
        $password = config('lifna.admin.password');

        if (is_string($password) && filled($password) && $password !== 'password') {
            return $password;
        }

        if (app()->environment('production')) {
            throw new \RuntimeException('Set ADMIN_PASSWORD to a strong value before seeding production.');
        }

        return 'Local-admin-password1!';
    }
}
