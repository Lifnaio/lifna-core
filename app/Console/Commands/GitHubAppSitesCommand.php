<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Services\GitHubService;
use Illuminate\Console\Command;

class GitHubAppSitesCommand extends Command
{
    protected $signature = 'lifna:github-app-sites
        {--clear-legacy-tokens : Delete the stored OAuth token copy from sites that now use the GitHub App}';

    protected $description = 'Link GitHub sites to the Lifna GitHub App and list the ones still on legacy OAuth tokens';

    public function handle(GitHubService $github): int
    {
        if (! $github->usesGitHubApp()) {
            $this->error('The GitHub App is not configured (LIFNA_GITHUB_APP_ID and LIFNA_GITHUB_APP_PRIVATE_KEY_PATH).');

            return self::FAILURE;
        }

        $clear = (bool) $this->option('clear-legacy-tokens');
        $onApp = 0;
        $legacy = 0;

        $sites = Site::query()
            ->where('type', 'github')
            ->whereNotNull('git_remote_url')
            ->orderBy('slug')
            ->get();

        foreach ($sites as $site) {
            if ($github->installationIdForSite($site) === null) {
                $legacy++;
                $this->warn("{$site->slug}: App not installed on this repository; still using the legacy token.");

                continue;
            }

            $onApp++;
            if ($clear && filled($site->getGitTokenDecrypted())) {
                $site->forceFill(['git_token' => null])->save();
                $this->info("{$site->slug}: using the GitHub App; legacy token deleted.");
            } else {
                $this->line("{$site->slug}: using the GitHub App.");
            }
        }

        $this->newLine();
        $this->info("Checked {$sites->count()} site(s). On the GitHub App: {$onApp}. Still on legacy tokens: {$legacy}.");

        return self::SUCCESS;
    }
}
