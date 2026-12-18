<?php

namespace App\Services;

use App\Exceptions\ShellSessionLimitException;
use App\Exceptions\ShellUnavailableException;
use App\Models\Environment;
use App\Models\ShellSession;
use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;

class ShellSessionStarter
{
    public function __construct(
        private readonly ShellTokenService $tokens,
        private readonly ActionRecorder $recorder,
        private readonly SiteProvisioningService $provisioner,
        private readonly LogRedactor $redactor,
    ) {}

    /**
     * Callers must have authorised SitePolicy::update first: a shell is full
     * filesystem and drush access.
     *
     * @param  list<string>|null  $command  Run this argv non-interactively instead of a login shell.
     * @return array{ws_url: string, token: string, expires_at: string, env_name: string, site_name: string}
     *
     * @throws ShellSessionLimitException
     * @throws ShellUnavailableException
     */
    public function start(User $user, Environment $env, ?array $command = null, bool $tty = true, string $via = 'browser'): array
    {
        if (! $this->tokens->isConfigured()) {
            throw new ShellUnavailableException("The console isn't available on this Lifna install yet.");
        }

        // Hard cap: 5 new sessions/min per user (across all sites). Prevents a
        // compromised account from exhausting the host with `docker exec` workers.
        $key = 'shell-open:' . $user->id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            throw new ShellSessionLimitException('Too many console sessions opened recently. Try again in ' . RateLimiter::availableIn($key) . 's.');
        }
        RateLimiter::hit($key, 60);

        // Concurrent cap: 3 active (issued + not yet ended) sessions for this user.
        // Prevents a tab-leak from holding open dozens of PTYs.
        $activeCount = ShellSession::where('user_id', $user->id)
            ->whereNull('ended_at')
            ->where('issued_at', '>=', now()->subMinutes(20))
            ->count();
        if ($activeCount >= 3) {
            throw new ShellSessionLimitException('You already have ' . $activeCount . ' active console sessions. Close one first.');
        }

        $site = $env->site;
        if (! $site instanceof Site) {
            throw new RuntimeException('Environment has no site.');
        }

        $minted = $this->tokens->mint(
            $user,
            $env,
            $this->provisioner->containerNameFor($env),
            command: $command,
            tty: $tty,
        );

        $message = $command === null
            ? "Waiting for console connection on {$env->name}."
            : 'Waiting to run `' . $this->redactor->redact(implode(' ', $command)) . "` on {$env->name}.";
        if ($via === 'cli') {
            $message .= ' Started from the Lifna CLI.';
        }

        $action = $this->recorder->start('shell', $site, $env, $user, $message);
        $action->update(['status' => 'pending']);

        ShellSession::create([
            'environment_id' => $env->id,
            'user_id' => $user->id,
            'action_id' => $action->id,
            'jti' => $minted['jti'],
            'issued_at' => now(),
        ]);

        return [
            'ws_url' => config()->string('lifna.shell.broker_ws_url', ''),
            'token' => $minted['token'],
            'expires_at' => $minted['expires_at']->toIso8601String(),
            'env_name' => $env->name,
            'site_name' => $site->name,
        ];
    }
}
