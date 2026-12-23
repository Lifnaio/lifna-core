<?php

declare(strict_types=1);

namespace App\Console\Commands\Demo;

use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Services\Demo\DemoMode;
use Illuminate\Console\Command;

/**
 * Puts the demo's first-visit account back to an empty workspace so onboarding can be tried again.
 * Everything else in the demo, other accounts' sites included, is left as it is.
 */
class DemoReplayOnboardingCommand extends Command
{
    protected $signature = 'lifna:demo:replay-onboarding';

    protected $description = 'Empty the demo first-visit account (new@) so onboarding starts again. Touches nothing else. Never runs in production';

    public function handle(): int
    {
        $refusal = DemoMode::refusal();
        if ($refusal !== null) {
            $this->error($refusal);

            return self::FAILURE;
        }

        $user = User::where('email', DemoMode::email('new'))->first();
        if (! $user instanceof User) {
            $this->error('The demo first-visit account does not exist. Seed the demo first.');

            return self::FAILURE;
        }

        $sites = Site::where('user_id', $user->id)->get();
        foreach ($sites as $site) {
            // Soft-deleted sites keep their address, so free it for the next run through onboarding.
            $site->forceFill(['slug' => $site->slug . '-replayed-' . now()->timestamp])->save();
            $site->environments()->delete();
            $site->delete();
        }
        $servers = Server::where('user_id', $user->id)->update(['status' => 'revoked', 'revoked_at' => now()]);

        $this->info("Emptied {$user->email}: {$sites->count()} sites removed and {$servers} servers disconnected. Sign in as it to start onboarding again.");

        return self::SUCCESS;
    }
}
