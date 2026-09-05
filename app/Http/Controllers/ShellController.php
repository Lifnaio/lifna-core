<?php

namespace App\Http\Controllers;

use App\Models\ShellSession;
use App\Models\Site;
use App\Services\ActionRecorder;
use App\Services\ShellTokenService;
use App\Services\SiteProvisioningService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

class ShellController extends Controller
{
    public function __construct(
        private readonly ShellTokenService $tokens,
        private readonly ActionRecorder $recorder,
        private readonly SiteProvisioningService $provisioner,
    ) {}

    /**
     * Issue a one-time shell token and open an Action.
     * The browser modal will use this to connect to the broker over WSS.
     */
    public function start(Request $request, string $slug, string $envSlug)
    {
        $site = Site::where('slug', $slug)->firstOrFail();
        // Opening a shell == full filesystem + drush access. Requires write-level
        // permission, not view, even though the activity feed audits everything.
        $this->authorize('update', $site);

        // Hard cap: 5 new sessions/min per user (across all sites). Prevents a
        // compromised account from exhausting the host with `docker exec` workers.
        $key = 'shell-open:' . $request->user()->id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return response()->json([
                'error' => 'Too many shell sessions opened recently. Try again in '
                    . RateLimiter::availableIn($key) . 's.',
            ], 429);
        }
        RateLimiter::hit($key, 60);

        // Concurrent cap: 3 active (issued + not yet ended) sessions for this user.
        // Prevents a tab-leak from holding open dozens of PTYs.
        $activeCount = ShellSession::where('user_id', $request->user()->id)
            ->whereNull('ended_at')
            ->where('issued_at', '>=', now()->subMinutes(20))
            ->count();
        if ($activeCount >= 3) {
            return response()->json([
                'error' => 'You already have ' . $activeCount . ' active shell sessions. Close one first.',
            ], 429);
        }

        $env = $site->environments()->where('slug', $envSlug)->firstOrFail();

        $minted = $this->tokens->mint(
            $request->user(),
            $env,
            $this->provisioner->containerNameFor($env),
        );

        $action = $this->recorder->start(
            'shell',
            $site,
            $env,
            $request->user(),
            "Waiting for shell connection on {$env->name}.",
        );
        $action->update(['status' => 'pending']);

        ShellSession::create([
            'environment_id' => $env->id,
            'user_id' => $request->user()->id,
            'action_id' => $action->id,
            'jti' => $minted['jti'],
            'issued_at' => now(),
        ]);

        return response()->json([
            'ws_url' => config('lifna.shell.broker_ws_url'),
            'token' => $minted['token'],
            'expires_at' => $minted['expires_at']->toIso8601String(),
            'env_name' => $env->name,
            'site_name' => $site->name,
        ]);
    }
}
