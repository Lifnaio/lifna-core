<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Spatie\Permission\Models\Role;

class MakeSuperAdminCommand extends Command
{
    protected $signature = 'lifna:super-admin {email : Email address of an existing account}';

    protected $description = 'Give an existing account the admin role, keeping its other roles';

    public function handle(): int
    {
        $email = strtolower(trim((string) $this->argument('email')));
        $user = User::where('email', $email)->first();

        if ($user === null) {
            $this->error("No account uses {$email}. Sign up with that address first, then run this again.");

            return self::FAILURE;
        }

        if ($user->isAdmin()) {
            $this->info("{$user->email} is already an admin.");

            return self::SUCCESS;
        }

        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
        $user->assignRole('admin');

        $this->info("{$user->email} is now an admin. Sign out and back in to see the admin dashboard.");

        return self::SUCCESS;
    }
}
