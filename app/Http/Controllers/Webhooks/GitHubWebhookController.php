<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Jobs\DeployEnvironmentJob;
use App\Jobs\ReconcilePilotUpdatesJob;
use App\Jobs\ReportPreviewStatusJob;
use App\Models\Action;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\PreviewRequest;
use App\Models\Site;
use App\Services\DeploymentService;
use App\Services\PilotApi\PilotPreviewService;
use App\Services\PreviewEnvironmentCleanupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class GitHubWebhookController extends Controller
{
    public function handle(Request $request, DeploymentService $deployments, PreviewEnvironmentCleanupService $previews, PilotPreviewService $pilotPreviews): JsonResponse
    {
        if ($request->header('X-GitHub-Event') === 'pull_request') {
            return $this->handlePullRequest($request, $previews, $pilotPreviews);
        }

        if ($request->header('X-GitHub-Event') !== 'push') {
            return response()->json(['ok' => true, 'ignored' => true]);
        }

        $payload = $request->validate([
            'ref' => ['required', 'string'],
            'after' => ['nullable', 'string', 'max:100'],
            'head_commit.message' => ['nullable', 'string', 'max:500'],
            'repository.full_name' => ['required', 'string', 'max:255'],
        ]);

        $branch = $this->branchFromRef((string) $payload['ref']);
        if (! $branch) {
            return response()->json(['ok' => true, 'ignored' => true]);
        }

        $repository = strtolower((string) $payload['repository']['full_name']);
        $commitHash = isset($payload['after']) ? (string) $payload['after'] : null;

        // Deleting a branch sends a push whose "after" is all zeros.
        $deleted = $request->boolean('deleted') || ($commitHash !== null && $commitHash !== '' && trim($commitHash, '0') === '');
        $commitMessage = isset($payload['head_commit']['message'])
            ? substr((string) $payload['head_commit']['message'], 0, 255)
            : null;
        $matched = 0;

        $sites = Site::query()
            ->where('type', 'github')
            ->where('git_provider', 'github')
            ->where('status', 'active')
            ->get()
            ->filter(fn (Site $site): bool => $this->repositoryMatches($site, $repository));

        foreach ($sites as $site) {
            $previews->checkAfterPush($site, $branch, $deleted);
        }

        // There is nothing to deploy from a deleted branch.
        if ($deleted) {
            return response()->json(['ok' => true, 'ignored' => true]);
        }

        foreach ($sites as $site) {
            if ($branch === ($site->git_default_branch ?: 'main') && $commitHash && preg_match('/^[a-f0-9]{40}$/i', $commitHash) && trim($commitHash, '0') !== '') {
                ReconcilePilotUpdatesJob::dispatch($site->id)->onQueue('security-updates');
            }

            /** @var \Illuminate\Database\Eloquent\Collection<int, Environment> $environments */
            // A stopped preview catches up with its branch when it is started again.
            $environments = $site->environments()
                ->where('branch', $branch)
                ->where('status', '!=', 'deploying')
                ->where(fn ($query) => $query->where('type', '!=', 'preview')->orWhereNotIn('status', ['paused', 'pausing']))
                ->get();

            foreach ($environments as $env) {
                $matched++;
                $this->handleEnvironmentPush($site, $env, $repository, $branch, $commitHash, $commitMessage, $deployments);
            }
        }

        if ($matched === 0) {
            Log::info('GitHub push webhook had no matching Lifna environment', [
                'repository' => $repository,
                'branch' => $branch,
            ]);
        }

        return response()->json(['ok' => true, 'matched' => $matched]);
    }

    private function handlePullRequest(Request $request, PreviewEnvironmentCleanupService $previews, PilotPreviewService $pilotPreviews): JsonResponse
    {
        if (in_array($request->input('action'), ['opened', 'reopened'], true)) {
            return $this->reportPreviewForPullRequest($request, $pilotPreviews);
        }

        if ($request->input('action') !== 'closed') {
            return response()->json(['ok' => true, 'ignored' => true]);
        }

        $payload = $request->validate([
            'number' => ['required', 'integer'],
            'repository.full_name' => ['required', 'string', 'max:255'],
            'pull_request.head.ref' => ['required', 'string', 'max:255'],
            'pull_request.head.repo.full_name' => ['nullable', 'string', 'max:255'],
            'pull_request.merged_at' => ['nullable', 'date'],
            'pull_request.closed_at' => ['nullable', 'date'],
        ]);

        $repository = strtolower((string) $payload['repository']['full_name']);
        $headRepository = strtolower((string) ($payload['pull_request']['head']['repo']['full_name'] ?? ''));

        // A fork's branch can share a name with one of ours; its merge says nothing about our branch.
        if ($headRepository !== $repository) {
            return response()->json(['ok' => true, 'ignored' => true]);
        }

        $branch = (string) $payload['pull_request']['head']['ref'];
        $merged = $request->input('pull_request.merged') === true;
        $endedAt = $payload['pull_request']['merged_at'] ?? $payload['pull_request']['closed_at'] ?? null;
        $closedAt = $endedAt !== null ? Carbon::parse($endedAt) : null;
        $queued = 0;

        $sites = Site::query()
            ->where('type', 'github')
            ->where('git_provider', 'github')
            ->get()
            ->filter(fn (Site $site): bool => $this->repositoryMatches($site, $repository));

        foreach ($sites as $site) {
            $queued += $previews->queueForClosedPullRequest($site, $branch, (int) $payload['number'], $closedAt, $merged);
        }

        return response()->json(['ok' => true, 'queued' => $queued]);
    }

    /**
     * A test environment made before its pull request was opened says so on the new
     * pull request. A pull request Lifna Pilot opened gets a preview, on sites connected to Pilot.
     */
    private function reportPreviewForPullRequest(Request $request, PilotPreviewService $pilotPreviews): JsonResponse
    {
        $payload = $request->validate([
            'number' => ['required', 'integer'],
            'repository.full_name' => ['required', 'string', 'max:255'],
            'pull_request.head.ref' => ['required', 'string', 'max:255'],
            'pull_request.head.sha' => ['nullable', 'string', 'regex:/^[a-f0-9]{40}$/i'],
            'pull_request.head.repo.full_name' => ['nullable', 'string', 'max:255'],
            'pull_request.user.login' => ['nullable', 'string', 'max:255'],
        ]);

        $repository = strtolower((string) $payload['repository']['full_name']);
        if (strtolower((string) ($payload['pull_request']['head']['repo']['full_name'] ?? '')) !== $repository) {
            return response()->json(['ok' => true, 'ignored' => true]);
        }

        $branch = (string) $payload['pull_request']['head']['ref'];
        $reported = 0;

        $sites = Site::query()
            ->where('type', 'github')
            ->where('git_provider', 'github')
            ->get()
            ->filter(fn (Site $site): bool => $this->repositoryMatches($site, $repository));

        $author = $payload['pull_request']['user']['login'] ?? null;
        $headSha = isset($payload['pull_request']['head']['sha']) ? strtolower((string) $payload['pull_request']['head']['sha']) : null;
        $previewed = 0;

        foreach ($sites as $site) {
            if ($pilotPreviews->startForPullRequest($site, $branch, (int) $payload['number'], $author, $headSha) instanceof PreviewRequest) {
                $previewed++;
            }

            $environments = Environment::query()->where('site_id', $site->id)->where('type', 'preview')->where('branch', $branch)->get();
            foreach ($environments as $env) {
                ReportPreviewStatusJob::dispatchFor($env);
                $reported++;
            }
        }

        return response()->json(['ok' => true, 'reported' => $reported, 'previewed' => $previewed]);
    }

    private function branchFromRef(string $ref): ?string
    {
        return str_starts_with($ref, 'refs/heads/') ? substr($ref, 11) : null;
    }

    private function repositoryMatches(Site $site, string $repository): bool
    {
        $remote = $site->git_remote_url;
        if (! $remote) {
            return false;
        }

        if (! preg_match('/github\.com[:\/]([^\/:]+\/[^\/]+?)(?:\.git)?$/', $remote, $matches)) {
            return false;
        }

        return strtolower((string) preg_replace('/\.git$/', '', $matches[1])) === $repository;
    }

    private function deploymentExists(Environment $env, string $commitHash): bool
    {
        return Deployment::query()
            ->where('environment_id', $env->id)
            ->where('commit_hash', $commitHash)
            ->where('trigger', 'auto')
            ->exists();
    }

    private function handleEnvironmentPush(
        Site $site,
        Environment $env,
        string $repository,
        string $branch,
        ?string $commitHash,
        ?string $commitMessage,
        DeploymentService $deployments,
    ): void {
        if (! $commitHash) {
            $this->queueEnvironmentPush($site, $env, $repository, $branch, $commitHash, $commitMessage, $deployments);

            return;
        }

        // GitHub can deliver matching webhook subscriptions concurrently. The check below
        // must be guarded so two requests cannot both pass it before either writes a row.
        $lock = Cache::lock("github-push:{$env->id}:{$commitHash}", 30);
        if (! $lock->get()) {
            return;
        }

        try {
            if ($this->deploymentExists($env, $commitHash)) {
                return;
            }

            $this->queueEnvironmentPush($site, $env, $repository, $branch, $commitHash, $commitMessage, $deployments);
        } finally {
            $lock->release();
        }
    }

    private function queueEnvironmentPush(
        Site $site,
        Environment $env,
        string $repository,
        string $branch,
        ?string $commitHash,
        ?string $commitMessage,
        DeploymentService $deployments,
    ): void {
        if ($env->holdsAutomaticDeploys()) {
            $deployment = $deployments->deploy(
                site: $site,
                env: $env,
                branch: $branch,
                trigger: 'auto',
                commitHash: $commitHash,
                commitMessage: $commitMessage,
            );
            $this->recordCodePush($site, $env, $repository, $branch, $commitHash, $commitMessage, 'queued', $deployment->id);

            return;
        }

        $this->recordCodePush($site, $env, $repository, $branch, $commitHash, $commitMessage, 'deploying');

        DeployEnvironmentJob::dispatch(
            $site,
            $env,
            $branch,
            null,
            'auto',
            null,
            $commitHash,
            $commitMessage,
        )->onQueue('deployments');
    }

    private function recordCodePush(
        Site $site,
        Environment $env,
        string $repository,
        string $branch,
        ?string $commitHash,
        ?string $commitMessage,
        string $deploymentStatus,
        ?int $deploymentId = null,
    ): void {
        if ($commitHash && $this->codePushActionExists($env, $commitHash)) {
            return;
        }

        Action::create([
            'site_id' => $site->id,
            'environment_id' => $env->id,
            'type' => 'code_push',
            'status' => 'success',
            'progress' => 100,
            'message' => $commitMessage ? substr($commitMessage, 0, 255) : 'Push received from GitHub.',
            'log' => '[' . now()->toTimeString() . '] Push received from GitHub.' . "\n",
            'metadata' => [
                'provider' => 'github',
                'repository' => $repository,
                'branch' => $branch,
                'commit_hash' => $commitHash,
                'commit_url' => $site->gitCommitUrl($commitHash),
                'deployment_status' => $deploymentStatus,
                'deployment_id' => $deploymentId,
            ],
            'started_at' => now(),
            'finished_at' => now(),
            'duration_seconds' => 0,
        ]);
    }

    private function codePushActionExists(Environment $env, string $commitHash): bool
    {
        return Action::query()
            ->where('environment_id', $env->id)
            ->where('type', 'code_push')
            ->where('metadata->commit_hash', $commitHash)
            ->exists();
    }
}
