<?php

namespace App\Console\Commands;

use App\Models\Environment;
use App\Services\SiteProvisioningService;
use Illuminate\Console\Command;

class ScrubGitCredentialsCommand extends Command
{
    protected $signature = 'lifna:scrub-git-credentials
        {--site= : Only this site slug}
        {--recreate : Recreate containers that still carry LIFNA_GIT_TOKEN in their environment (restarts the site briefly)}';

    protected $description = 'Remove customer git tokens left in tenant checkouts and containers by older imports';

    public function handle(SiteProvisioningService $provisioner): int
    {
        $envs = Environment::query()
            ->whereHas('site', function ($q): void {
                $q->whereIn('type', ['github', 'gitlab'])->whereNotNull('git_remote_url');
                if ($this->option('site')) {
                    $q->where('slug', $this->option('site'));
                }
            })
            ->whereNotNull('server_path')
            ->with('site')
            ->get();

        $recreate = (bool) $this->option('recreate');
        $stillExposed = 0;
        $failed = 0;

        foreach ($envs as $env) {
            $label = ($env->site->slug ?? "site {$env->site_id}") . "/{$env->slug}";
            $result = $provisioner->scrubGitCredentials($env, $recreate);

            if (! $result['success']) {
                $failed++;
            }

            if ($result['recreated']) {
                $this->info("{$label}: remote cleaned, container recreated without the token.");
            } elseif ($result['token_in_container_env']) {
                $stillExposed++;
                $this->warn("{$label}: remote cleaned, but the container still has LIFNA_GIT_TOKEN. Re-run with --recreate.");
            } elseif ($result['success']) {
                $this->line("{$label}: clean.");
            } else {
                $this->error("{$label}: could not scrub. {$result['output']}");
            }
        }

        $this->newLine();
        $this->info("Checked {$envs->count()} environment(s). Still exposed: {$stillExposed}. Failed: {$failed}.");

        return $failed === 0 && $stillExposed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
