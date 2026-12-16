<?php

namespace App\Services\PilotApi;

use App\Jobs\RemovePilotPreviewJob;
use App\Models\Environment;
use App\Models\McpGrant;
use App\Models\PreviewRequest;
use App\Models\Site;
use App\Models\User;
use App\Services\EnvironmentService;
use App\Services\PreviewEnvironmentCleanupService;
use App\Services\PreviewLifecycleService;
use Illuminate\Support\Facades\Cache;

/**
 * Branch previews requested by Lifna Pilot. Pilot asks; Lifna decides, builds
 * and enforces the site's preview limit. Pilot can only stop or remove previews
 * that a Pilot request created, never ones people made in the dashboard.
 */
class PilotPreviewService
{
    public function __construct(
        private readonly EnvironmentService $environments,
        private readonly PreviewLifecycleService $lifecycle,
        private readonly PreviewEnvironmentCleanupService $cleanup,
    ) {}

    public function request(McpGrant $grant, User $user, Site $site, string $branch, ?string $commitSha, ?string $repository, ?string $externalRef): PreviewRequest
    {
        if ($site->type !== 'github' || $site->git_provider !== 'github') {
            throw new PilotApiException('unsupported_repository', "This site's code isn't on GitHub, so Lifna can't build previews of Pilot's branches for it.", 422);
        }

        $fullName = strtolower((string) $site->githubRepositoryFullName());
        if ($fullName === '') {
            throw new PilotApiException('unsupported_repository', "This site isn't connected to a GitHub repository.", 422);
        }
        if ($repository !== null && strtolower($repository) !== $fullName) {
            throw new PilotApiException('repository_mismatch', "This site builds from {$fullName}, not {$repository}.", 422);
        }

        if ($this->cleanup->isLongLivedBranch($site, $branch)) {
            throw new PilotApiException('branch_not_allowed', "{$branch} is one of the site's main branches, which already have their own environment.", 422);
        }

        $lock = Cache::lock("preview-request:{$site->id}:" . sha1($branch), 30);
        if (! $lock->get()) {
            throw new PilotApiException('busy', 'Another request for this preview is in progress. Try again shortly.', 409);
        }

        try {
            return $this->requestLocked($grant, $user, $site, $branch, $commitSha, $externalRef);
        } finally {
            $lock->release();
        }
    }

    public function remove(PreviewRequest $preview, User $user): void
    {
        if ($preview->removed_at !== null) {
            return;
        }

        $env = $preview->environment;
        $preview->update(['removed_at' => now()]);

        if (! $env instanceof Environment || $env->trashed() || ! $preview->created_environment || ! $env->isPreview()) {
            return;
        }

        // Another Pilot task may still be testing the same branch.
        $stillWanted = PreviewRequest::live()->where('environment_id', $env->id)->exists();
        if ($stillWanted || $env->status === 'deleting') {
            return;
        }

        RemovePilotPreviewJob::dispatch($env->id, $user->id)->onQueue('provisioning');
    }

    private function requestLocked(McpGrant $grant, User $user, Site $site, string $branch, ?string $commitSha, ?string $externalRef): PreviewRequest
    {
        $existing = Environment::query()
            ->where('site_id', $site->id)
            ->where('branch', $branch)
            ->where('status', '!=', 'deleting')
            ->first();

        if ($existing instanceof Environment && ! $existing->isPreview()) {
            throw new PilotApiException('branch_in_use', "{$existing->name} already runs {$branch}; it isn't a preview.", 409);
        }

        $live = PreviewRequest::live()
            ->where('site_id', $site->id)
            ->where('branch', $branch)
            ->when($existing instanceof Environment, fn ($q) => $q->where('environment_id', $existing?->id))
            ->where('external_ref', $externalRef)
            ->latest('id')
            ->first();

        if ($existing instanceof Environment) {
            $preview = $live ?? PreviewRequest::create([
                'site_id' => $site->id,
                'environment_id' => $existing->id,
                'user_id' => $user->id,
                'mcp_grant_id' => $grant->id,
                'branch' => $branch,
                'commit_sha' => $commitSha,
                'external_ref' => $externalRef,
                // Reused from an earlier request, so removing this one may remove it too.
                'created_environment' => PreviewRequest::where('environment_id', $existing->id)->where('created_environment', true)->exists(),
            ]);
            if ($commitSha !== null) {
                $preview->update(['commit_sha' => $commitSha]);
            }

            $this->lifecycle->queueStart($existing, $user, "Start preview of {$branch} for Lifna Pilot");

            return $preview;
        }

        if (! $site->canAddTestEnvironment()) {
            throw new PilotApiException('preview_limit_reached', 'This site already has its maximum of ' . config()->integer('lifna.max_preview_environments') . ' test environments. Remove one in Lifna, or wait for a pull request to merge or close.', 409, [
                'limit' => config()->integer('lifna.max_preview_environments'),
                'in_use' => $site->testEnvironmentCount(),
            ]);
        }

        $production = $site->productionEnvironment;
        $env = $this->environments->createPreviewEnvironment($site, $branch, $production instanceof Environment ? $production->slug : 'main');

        return PreviewRequest::create([
            'site_id' => $site->id,
            'environment_id' => $env->id,
            'user_id' => $user->id,
            'mcp_grant_id' => $grant->id,
            'branch' => $branch,
            'commit_sha' => $commitSha,
            'external_ref' => $externalRef,
            'created_environment' => true,
        ]);
    }
}
