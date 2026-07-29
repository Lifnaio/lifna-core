<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Jobs\DeployEnvironmentJob;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Site;
use App\Services\DeploymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class GitHubWebhookController extends Controller
{
    public function handle(Request $request, DeploymentService $deployments): JsonResponse
    {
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
            /** @var \Illuminate\Database\Eloquent\Collection<int, Environment> $environments */
            $environments = $site->environments()
                ->where('branch', $branch)
                ->where('status', '!=', 'deploying')
                ->get();

            foreach ($environments as $env) {
                if ($commitHash && $this->deploymentExists($env, $commitHash)) {
                    $matched++;

                    continue;
                }

                $matched++;
                if ($env->isManualDeploy()) {
                    $deployments->deploy(
                        site: $site,
                        env: $env,
                        branch: $branch,
                        trigger: 'auto',
                        commitHash: $commitHash,
                        commitMessage: $commitMessage,
                    );

                    continue;
                }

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
        }

        if ($matched === 0) {
            Log::info('GitHub push webhook had no matching Lifna environment', [
                'repository' => $repository,
                'branch' => $branch,
            ]);
        }

        return response()->json(['ok' => true, 'matched' => $matched]);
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
}
