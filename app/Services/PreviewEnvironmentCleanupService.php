<?php

namespace App\Services;

use App\Jobs\DeletePreviewEnvironmentJob;
use App\Jobs\RemoveMergedPreviewsJob;
use App\Models\Environment;
use App\Models\Site;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Removes a branch's test environment once the pull request for that branch
 * is merged, so finished work doesn't keep using a test slot and a container.
 */
class PreviewEnvironmentCleanupService
{
    public function __construct(
        private readonly EnvironmentService $environments,
        private readonly ActionRecorder $recorder,
        private readonly GitHubService $github,
    ) {}

    /**
     * Test environments that a merge of $branch finishes. The site's default
     * and develop branches are long-lived, so a release PR from them never
     * removes their environment.
     *
     * @return Collection<int, Environment>
     */
    public function environmentsForMergedBranch(Site $site, string $branch): Collection
    {
        if ($branch === '' || $this->isLongLivedBranch($site, $branch)) {
            return collect();
        }

        return Environment::query()
            ->where('site_id', $site->id)
            ->where('type', 'preview')
            ->where('branch', $branch)
            ->where('status', '!=', 'deleting')
            ->get();
    }

    public function queueForMergedPullRequest(Site $site, string $branch, int $number, ?Carbon $mergedAt = null): int
    {
        $queued = 0;
        foreach ($this->environmentsForMergedBranch($site, $branch) as $env) {
            // A test site created after the merge belongs to new work on a reused branch name.
            if ($mergedAt instanceof Carbon && $env->created_at !== null && $env->created_at->gt($mergedAt)) {
                continue;
            }
            DeletePreviewEnvironmentJob::dispatch($env->id, $number)->onQueue('provisioning');
            $queued++;
        }

        return $queued;
    }

    /**
     * GitHub sends a merge as a push to the base branch, and often a branch deletion, as well as a pull
     * request event. Checking on those too means a preview still goes promptly if that event never comes.
     */
    public function checkAfterPush(Site $site, string $branch, bool $deleted): void
    {
        if (! $deleted && ! $this->isLongLivedBranch($site, $branch)) {
            return;
        }
        if ($this->removablePreviews($site)->isEmpty()) {
            return;
        }

        // GitHub can send the push a moment before it reports the pull request as merged.
        RemoveMergedPreviewsJob::dispatch($site->id)->onQueue('provisioning')->delay(now()->addSeconds(30));
    }

    /** @return Collection<int, Environment> */
    public function removablePreviews(Site $site): Collection
    {
        return Environment::query()
            ->where('site_id', $site->id)
            ->where('type', 'preview')
            ->where('status', '!=', 'deleting')
            ->whereNotNull('branch')
            ->whereNotIn('branch', $this->longLivedBranches($site))
            ->get();
    }

    public function findMergedPullRequest(Site $site, Environment $env): ?int
    {
        return $this->mergedPullRequestFor($env, $this->github->pullRequestsForBranch($site, (string) $env->branch));
    }

    /**
     * The merged pull request that finished $env's branch, given GitHub's pull
     * requests for that branch. An open one means work on the branch continues.
     *
     * @param  list<array{number: int, state: string, merged_at: ?string}>  $pulls
     */
    public function mergedPullRequestFor(Environment $env, array $pulls): ?int
    {
        if (collect($pulls)->contains(fn (array $pull): bool => $pull['state'] === 'open')) {
            return null;
        }

        foreach ($pulls as $pull) {
            if ($pull['merged_at'] === null) {
                continue;
            }
            if ($env->created_at === null || Carbon::parse($pull['merged_at'])->gte($env->created_at)) {
                return $pull['number'];
            }
        }

        return null;
    }

    public function isLongLivedBranch(Site $site, string $branch): bool
    {
        return in_array($branch, $this->longLivedBranches($site), true);
    }

    /** Returns false while the environment is busy, so the caller can retry later. */
    public function remove(Environment $env, int $pullRequestNumber): bool
    {
        $site = $env->site;
        if (! $env->isPreview() || $env->trashed() || ! $site instanceof Site) {
            return true;
        }
        if (in_array($env->status, ['provisioning', 'deploying'], true)) {
            return false;
        }

        $action = $this->recorder->start(
            'environment_delete',
            $site,
            $env,
            null,
            "Deleting test environment {$env->name}: pull request #{$pullRequestNumber} was merged",
        );
        $action->update(['metadata' => ['pull_request_number' => $pullRequestNumber, 'branch' => $env->branch]]);

        try {
            $this->environments->deleteEnvironment($env);
        } catch (\Throwable $e) {
            $action->fail('Could not delete the test environment: ' . $e->getMessage());

            throw $e;
        }

        $action->succeed("Test environment {$env->name} deleted after pull request #{$pullRequestNumber} was merged.");

        return true;
    }

    /** @return list<string> */
    private function longLivedBranches(Site $site): array
    {
        return array_values(array_filter([
            $site->git_default_branch ?: 'main',
            $site->git_develop_branch,
        ], fn (?string $branch): bool => $branch !== null && $branch !== ''));
    }
}
