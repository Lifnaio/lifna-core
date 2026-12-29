<?php

declare(strict_types=1);

namespace App\Console\Commands\Demo;

use App\Models\Site;
use App\Models\User;
use App\Services\Demo\DemoMode;
use App\Services\Demo\DemoSeeder;
use Illuminate\Console\Command;

class DemoSeedCommand extends Command
{
    protected $signature = 'lifna:demo:seed
        {--if-enabled : Do nothing, successfully, unless demo mode is on. For Laravel Cloud deploy commands}';

    protected $description = 'Fill an empty preview install with the demonstration data and test accounts. Never runs in production';

    public function handle(DemoSeeder $seeder): int
    {
        $refusal = DemoMode::refusal();
        if ($refusal !== null) {
            if ($this->option('if-enabled')) {
                $this->info("Demo data skipped. {$refusal}");

                return self::SUCCESS;
            }
            $this->error($refusal);

            return self::FAILURE;
        }

        if (DemoSeeder::alreadySeeded()) {
            $this->info('Demo data is already here. Keeping it, and everything testers have changed since.');

            return self::SUCCESS;
        }

        $users = User::withTrashed()->count();
        $sites = Site::withTrashed()->count();
        if ($users > 0 || $sites > 0) {
            $this->error("This install already has {$users} account(s) and {$sites} site(s) of its own. Demo data only goes into an empty install.");

            return self::FAILURE;
        }

        $accounts = $seeder->seed();
        $password = config('lifna.demo.password');
        $shared = is_string($password) && strlen($password) >= 16;

        $this->info('Demo data added: 7 sites, a dedicated server, the Meridian Studio team, an agency, a support ticket and a workspace in each billing state.');
        $this->table(['Role', 'Email', 'Password'], array_map(fn (array $account): array => [
            $account['role'], $account['email'], $shared ? '(LIFNA_DEMO_PASSWORD)' : $account['password'],
        ], $accounts));
        if (! $shared) {
            if (is_string($password) && $password !== '') {
                $this->warn('LIFNA_DEMO_PASSWORD was not used, because it is shorter than 16 characters.');
            }
            // Stored only as hashes; this output is the one place they appear.
            $this->warn('These passwords are shown once. Set LIFNA_DEMO_PASSWORD (16+ characters) to use one secret you control instead.');
        }

        return self::SUCCESS;
    }
}
