<?php

namespace App\Console\Commands;

use App\Jobs\DeletePreviewEnvironmentJob;
use App\Models\Environment;
use App\Models\Site;
use App\Services\GitHubService;
use App\Services\PreviewEnvironmentCleanupService;
use Illuminate\Console\Command;

class CleanupMergedPreviewEnvironmentsCommand extends Command
{
    protected $signature = 'lifna:cleanup-merged-previews {--dry-run : List what would be deleted without deleting it}';

    protected $description = 'Delete test environments whose pull request was merged or closed, catching any GitHub webhook that never arrived';

    public function handle(GitHubService $github, PreviewEnvironmentCleanupService $cleanup): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $queued = 0;

        $environments = Environment::query()
            ->with('site')
            ->where('type', 'preview')
            ->where('status', '!=', 'deleting')
            ->whereNotNull('branch')
            ->whereHas('site', fn ($query) => $query->where('type', 'github')->where('git_provider', 'github'))
            ->get();

        foreach ($environments as $env) {
            $site = $env->site;
            if (! $site instanceof Site) {
                continue;
            }
            if (! $site->preview_cleanup_on_close) {
                continue;
            }
            if ($cleanup->isLongLivedBranch($site, (string) $env->branch)) {
                continue;
            }

            try {
                $closed = $cleanup->closedPullRequestFor($env, $github->pullRequestsForBranch($site, (string) $env->branch));
            } catch (\Throwable $e) {
                $this->warn("{$site->slug}/{$env->slug}: {$e->getMessage()}");

                continue;
            }
            if ($closed === null) {
                continue;
            }

            if ($dryRun) {
                $this->line("{$site->slug}/{$env->slug}: would delete (pull request #{$closed['number']} " . ($closed['merged'] ? 'merged' : 'closed') . ')');
            } else {
                DeletePreviewEnvironmentJob::dispatch($env->id, $closed['number'], $closed['merged'])->onQueue('provisioning');
            }
            $queued++;
        }

        $this->info($dryRun
            ? "Dry run: {$queued} test environment(s) would be deleted."
            : "Queued deletion of {$queued} test environment(s).");

        return self::SUCCESS;
    }
}
