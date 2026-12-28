<?php

namespace App\Services;

use App\Jobs\DeletePreviewEnvironmentJob;
use App\Jobs\RemoveMergedPreviewsJob;
use App\Models\Environment;
use App\Models\PreviewRequest;
use App\Models\Site;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Removes a branch's test environment once the pull request for that branch
 * is merged or closed, so finished work doesn't keep using a test slot and a container.
 */
class PreviewEnvironmentCleanupService
{
    public function __construct(
        private readonly EnvironmentService $environments,
        private readonly ActionRecorder $recorder,
        private readonly GitHubService $github,
    ) {}

    /**
     * Test environments that merging or closing $branch's pull request finishes. The site's default
     * and develop branches are long-lived, so a release PR from them never
     * removes their environment.
     *
     * @return Collection<int, Environment>
     */
    public function environmentsForClosedBranch(Site $site, string $branch): Collection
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

    public function queueForClosedPullRequest(Site $site, string $branch, int $number, ?Carbon $closedAt = null, bool $merged = true): int
    {
        $queued = 0;
        if (! $site->preview_cleanup_on_close) {
            return 0;
        }
        $environments = $this->environmentsForClosedBranch($site, $branch);
        if (! $merged) {
            // Closing without merging only ends the preview Lifna built for that pull request. Previews people
            // made themselves, or that another pull request on the branch uses, are theirs to remove.
            $owned = PreviewRequest::live()->where('site_id', $site->id)->where('pull_request_number', $number)
                ->where('created_environment', true)->pluck('environment_id')->all();
            $environments = $environments->filter(fn (Environment $env): bool => in_array($env->id, $owned, true));
        }
        foreach ($environments as $env) {
            // A test site created after the pull request closed belongs to new work on a reused branch name.
            if ($closedAt instanceof Carbon && $env->created_at !== null && $env->created_at->gt($closedAt)) {
                continue;
            }
            DeletePreviewEnvironmentJob::dispatch($env->id, $number, $merged)->onQueue('provisioning');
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
        if (! $site->preview_cleanup_on_close) {
            return;
        }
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

    /** @return array{number: int, merged: bool}|null */
    public function findClosedPullRequest(Site $site, Environment $env): ?array
    {
        return $this->closedPullRequestFor($env, $this->github->pullRequestsForBranch($site, (string) $env->branch));
    }

    /**
     * The merged or closed pull request that finished $env's branch, given GitHub's
     * pull requests for that branch. An open one means work on the branch continues.
     *
     * @param  list<array{number: int, state: string, merged_at: ?string, closed_at?: ?string}>  $pulls
     * @return array{number: int, merged: bool}|null
     */
    public function closedPullRequestFor(Environment $env, array $pulls): ?array
    {
        if (collect($pulls)->contains(fn (array $pull): bool => $pull['state'] === 'open')) {
            return null;
        }

        foreach ($pulls as $pull) {
            $endedAt = $pull['merged_at'] ?? $pull['closed_at'] ?? null;
            if ($endedAt === null) {
                continue;
            }
            if ($env->created_at === null || Carbon::parse($endedAt)->gte($env->created_at)) {
                return ['number' => $pull['number'], 'merged' => $pull['merged_at'] !== null];
            }
        }

        return null;
    }

    public function isLongLivedBranch(Site $site, string $branch): bool
    {
        return in_array($branch, $this->longLivedBranches($site), true);
    }

    /**
     * Whether any pull request for the environment's branch is still open, per GitHub. Null when GitHub
     * can't be asked, in which case nothing is removed.
     */
    public function branchStillInReview(Environment $env, GitHubService $github): ?bool
    {
        $site = $env->site;
        if (! $site instanceof Site) {
            return null;
        }
        try {
            $pulls = $github->pullRequestsForBranch($site, (string) $env->branch);
        } catch (\Throwable) {
            return null;
        }

        return collect($pulls)->contains(fn (array $pull): bool => $pull['state'] === 'open');
    }

    /** Returns false while the environment is busy, so the caller can retry later. */
    public function remove(Environment $env, int $pullRequestNumber, bool $merged = true): bool
    {
        $site = $env->site;
        if (! $env->isPreview() || $env->trashed() || ! $site instanceof Site) {
            return true;
        }

        // Claimed under a row lock so a start, stop or deploy that begins now sees "deleting" and backs off.
        $claimed = DB::transaction(function () use ($env): ?bool {
            $locked = Environment::query()->whereKey($env->id)->lockForUpdate()->first();
            if (! $locked instanceof Environment) {
                return null;
            }
            if (in_array($locked->status, ['provisioning', 'deploying', 'pausing'], true)) {
                return false;
            }
            $locked->update(['status' => 'deleting']);

            return true;
        });
        if ($claimed === null) {
            return true;
        }
        if ($claimed === false) {
            return false;
        }
        $env->refresh();

        $outcome = $merged ? 'merged' : 'closed';
        $action = $this->recorder->start(
            'environment_delete',
            $site,
            $env,
            null,
            "Deleting test environment {$env->name}: pull request #{$pullRequestNumber} was {$outcome}",
        );
        $action->update(['metadata' => ['pull_request_number' => $pullRequestNumber, 'branch' => $env->branch]]);

        try {
            $this->environments->deleteEnvironment($env);
        } catch (\Throwable $e) {
            // Not left "deleting" forever: the job retries, and a person can still see and remove it.
            $env->update(['status' => 'failed', 'health_message' => 'Removing this preview failed: ' . mb_substr($e->getMessage(), 0, 200)]);
            $action->fail('Could not delete the test environment: ' . $e->getMessage());

            throw $e;
        }

        PreviewRequest::live()->where('environment_id', $env->id)->update(['removed_at' => now()]);
        $action->succeed("Test environment {$env->name} deleted after pull request #{$pullRequestNumber} was {$outcome}.");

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
