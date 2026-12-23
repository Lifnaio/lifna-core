<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\EmailSignupService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

class MakeSuperAdminCommand extends Command
{
    protected $signature = 'lifna:super-admin {email : Email address of the account}
        {--create : Create the account first if no account uses that address, and print a one-time password}
        {--name=Test Administrator : Name for an account made with --create}';

    protected $description = 'Give an account the admin role, keeping its other roles';

    public function handle(EmailSignupService $signup): int
    {
        $email = strtolower(trim((string) $this->argument('email')));
        $user = User::where('email', $email)->first();

        if ($user === null && $this->option('create')) {
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $this->error("{$email} is not an email address.");

                return self::FAILURE;
            }

            $password = Str::password(24);
            $name = $this->option('name');
            $user = $signup->createAccount(is_string($name) && filled($name) ? $name : 'Test Administrator', $email, $password);

            $this->info("Created an account for {$user->email}.");
            // Shown once and stored only as a hash. The person should change it after signing in.
            $this->line("Password: {$password}");
        }

        if ($user === null) {
            $this->error("No account uses {$email}. Sign up with that address first, or run this again with --create.");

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
