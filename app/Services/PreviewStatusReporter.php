<?php

namespace App\Services;

use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Site;
use Illuminate\Support\Carbon;

/**
 * Tells a pull request how its test environment is doing: one comment that is
 * edited as the environment changes, and a "Lifna" commit status on the head commit.
 */
class PreviewStatusReporter
{
    public function __construct(private readonly GitHubService $github) {}

    public function report(Environment $env): void
    {
        $site = Site::withTrashed()->find($env->site_id);
        if (! $env->isPreview() || ! $site instanceof Site || $site->git_provider !== 'github' || blank($env->branch)) {
            return;
        }

        $token = $this->github->siteAppToken($site, ['pull_requests' => 'write']);
        if ($token === null) {
            return;
        }

        $state = $this->stateFor($env);
        $removed = $state['key'] === 'removed';

        $pulls = collect($this->github->pullRequestsForBranch($site, (string) $env->branch, $token))
            // A removed environment only updates the comments it already left, including on the merged PR.
            ->filter(fn (array $pull): bool => $removed || $pull['state'] === 'open');
        if ($pulls->isEmpty()) {
            return;
        }

        $body = $this->commentBody($env, $site, $state);
        foreach ($pulls as $pull) {
            $this->github->upsertPullRequestComment($site, $token, $pull['number'], $this->marker($env), $body, create: ! $removed);
        }

        if ($removed || $state['status'] === null) {
            return;
        }

        $statusToken = $this->github->siteAppToken($site, ['statuses' => 'write']);
        if ($statusToken === null) {
            return;
        }

        $shas = $state['commit'] !== null ? [$state['commit']] : $pulls->pluck('head_sha')->filter(fn (mixed $sha): bool => is_string($sha) && $sha !== '')->unique()->all();
        foreach ($shas as $sha) {
            if (! is_string($sha)) {
                continue;
            }
            $this->github->createCommitStatus($site, $statusToken, $sha, $state['status'], $state['description'], $state['status'] === 'success' ? $env->url : $this->environmentUrl($site, $env));
        }
    }

    public function marker(Environment $env): string
    {
        return '<!-- lifna-preview:' . $env->id . ' -->';
    }

    /**
     * @return array{key: string, status: 'pending'|'success'|'failure'|null, description: string, commit: ?string, deployment: ?Deployment}
     */
    public function stateFor(Environment $env): array
    {
        if ($env->trashed() || $env->status === 'deleting') {
            return ['key' => 'removed', 'status' => null, 'description' => 'Test environment removed', 'commit' => null, 'deployment' => null];
        }

        $deployment = Deployment::query()
            ->where('environment_id', $env->id)
            ->whereIn('status', ['pending', 'running', 'success', 'failed'])
            ->latest('id')
            ->first();
        $commit = $deployment?->commit_hash && preg_match('/^[a-f0-9]{40}$/i', (string) $deployment->commit_hash) ? $deployment->commit_hash : null;

        return match ($env->status) {
            'provisioning', 'syncing' => ['key' => 'creating', 'status' => 'pending', 'description' => 'Creating test environment', 'commit' => null, 'deployment' => null],
            'deploying' => ['key' => 'deploying', 'status' => 'pending', 'description' => 'Deploying to test environment', 'commit' => $commit, 'deployment' => $deployment],
            'failed' => ['key' => 'failed', 'status' => 'failure', 'description' => $deployment?->isFailed() ? 'Deployment failed' : 'Test environment could not be created', 'commit' => $deployment?->isFailed() ? $commit : null, 'deployment' => $deployment?->isFailed() ? $deployment : null],
            'active' => ['key' => 'ready', 'status' => 'success', 'description' => 'Test environment deployed', 'commit' => $deployment?->isSuccess() ? $commit : null, 'deployment' => $deployment?->isSuccess() ? $deployment : null],
            default => ['key' => 'other', 'status' => null, 'description' => '', 'commit' => null, 'deployment' => null],
        };
    }

    /** @param  array{key: string, status: 'pending'|'success'|'failure'|null, description: string, commit: ?string, deployment: ?Deployment}  $state */
    public function commentBody(Environment $env, Site $site, array $state): string
    {
        $environmentUrl = $this->environmentUrl($site, $env);
        $deployment = $state['deployment'];
        $shortSha = $deployment?->commit_hash ? '`' . substr($deployment->commit_hash, 0, 7) . '`' : null;
        $logsLink = $deployment instanceof Deployment ? '[View deployment logs](' . route('deployments.show', ['slug' => $site->slug, 'deployment' => $deployment->id]) . ')' : '[View environment](' . $environmentUrl . ')';

        $lines = [$this->marker($env), '### ' . $this->heading(), ''];

        $lines = array_merge($lines, match ($state['key']) {
            'creating' => [
                "A test [environment]({$environmentUrl}) is being created for this pull request with a copy of production's content.",
                '',
                '⏳ **Creating environment**',
                'This comment updates when it is ready.',
            ],
            'deploying' => [
                "A test [environment]({$environmentUrl}) for this pull request was created.",
                '',
                '⏳ **Deploying**',
                ($shortSha ? "Deploying {$shortSha}" : 'Deploying the latest commit') . ', started at ' . $this->time($deployment instanceof Deployment ? $deployment->started_at : null) . '.',
                '',
                $logsLink,
            ],
            'failed' => [
                "A test [environment]({$environmentUrl}) for this pull request was created.",
                '',
                $deployment instanceof Deployment ? '❌ **Deployment failed**' : '❌ **Environment could not be created**',
                $deployment instanceof Deployment
                    ? 'The deployment' . ($shortSha ? " of {$shortSha}" : '') . " failed at {$this->time($deployment->finished_at)}."
                    : 'Lifna could not build the test environment. Retry it from the environment page.',
                '',
                $logsLink,
            ],
            'ready' => [
                "A test [environment]({$environmentUrl}) for this pull request was successfully created.",
                '',
                '✅ **Deployment successful**',
                $deployment instanceof Deployment
                    ? 'The latest deployment' . ($shortSha ? " {$shortSha}" : '') . " finished at {$this->time($deployment->finished_at)}."
                    : "The environment was ready at {$this->time($env->last_deploy_at ?? $env->updated_at)}.",
                '',
                "[Visit test site]({$env->url}) · {$logsLink}",
            ],
            'removed' => [
                '🗑️ **Test environment removed**',
                "The test environment for this pull request was removed at {$this->time($env->deleted_at ?? now())}.",
            ],
            default => [],
        });

        if (in_array($state['key'], ['creating', 'deploying', 'failed', 'ready'], true)) {
            $settingsUrl = route('environments.show', ['slug' => $site->slug, 'envSlug' => $env->slug]) . '#settings';
            $lines[] = '';
            $lines[] = '> The environment and its database are removed when this pull request is merged.';
            $lines[] = "> You can manage it in the [environment settings]({$settingsUrl}).";
        }

        return implode("\n", $lines) . "\n";
    }

    private function heading(): string
    {
        $appUrl = rtrim(config()->string('app.url'), '/');
        $host = (string) parse_url($appUrl, PHP_URL_HOST);

        // GitHub fetches images through its proxy, so a local Lifna's icon would show as broken.
        if (! str_starts_with($appUrl, 'https://') || $host === '' || preg_match('/(\.test|\.ddev\.site|localhost)$/', $host)) {
            return 'Lifna Test Environment';
        }

        return '<img src="' . $appUrl . '/images/lifna-icon-512.png" width="20" height="20" alt="" align="top"> Lifna Test Environment';
    }

    private function environmentUrl(Site $site, Environment $env): string
    {
        return route('environments.show', ['slug' => $site->slug, 'envSlug' => $env->slug]);
    }

    private function time(\DateTimeInterface|string|null $time): string
    {
        $time = match (true) {
            $time instanceof \DateTimeInterface => Carbon::instance($time),
            is_string($time) && $time !== '' => Carbon::parse($time),
            default => now(),
        };

        return $time->utc()->format('M j, Y g:i A') . ' UTC';
    }
}
