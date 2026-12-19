<?php

namespace App\Services;

use App\Jobs\DeletePreviewEnvironmentJob;
use App\Models\Environment;
use App\Models\Site;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Removes a branch's test environment once the pull request for that branch
 * is merged or closed, so finished work doesn't keep using a test slot and a container.
 */
class PreviewEnvironmentCleanupService
{
    public function __construct(
        private readonly EnvironmentService $environments,
        private readonly ActionRecorder $recorder,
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
        foreach ($this->environmentsForClosedBranch($site, $branch) as $env) {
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

    /** Returns false while the environment is busy, so the caller can retry later. */
    public function remove(Environment $env, int $pullRequestNumber, bool $merged = true): bool
    {
        $site = $env->site;
        if (! $env->isPreview() || $env->trashed() || ! $site instanceof Site) {
            return true;
        }
        if (in_array($env->status, ['provisioning', 'deploying'], true)) {
            return false;
        }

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
            $action->fail('Could not delete the test environment: ' . $e->getMessage());

            throw $e;
        }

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
