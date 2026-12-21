<?php

namespace App\Services\PilotApi;

use App\Models\Environment;
use App\Models\McpGrant;
use App\Models\PreviewRequest;
use App\Models\Site;
use App\Models\User;
use App\Services\EnvironmentService;
use App\Services\PreviewEnvironmentCleanupService;
use App\Services\PreviewLifecycleService;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;

/**
 * Previews of the pull requests Lifna Pilot opens. Pilot never builds anything
 * directly: its pull request starts the preview, the site's "Stop previews
 * after" setting stops it, and Pilot may only start that same preview again.
 */
class PilotPreviewService
{
    public function __construct(
        private readonly EnvironmentService $environments,
        private readonly PreviewLifecycleService $lifecycle,
        private readonly PreviewEnvironmentCleanupService $cleanup,
    ) {}

    public function isPilotAuthor(?string $login): bool
    {
        if ($login === null || $login === '') {
            return false;
        }

        $logins = array_map(fn (mixed $value): string => is_string($value) ? strtolower($value) : '', config()->array('lifna.pilot.github_logins'));

        return in_array(strtolower($login), $logins, true);
    }

    /**
     * The connection that lets Pilot preview this site: an active grant with the
     * previews permission, covering the site, whose person can still manage it.
     */
    public function connectionFor(Site $site): ?McpGrant
    {
        return McpGrant::active()
            ->with('user')
            ->where('scopes', 'like', '%' . McpGrant::SCOPE_PREVIEWS . '%')
            ->latest('id')
            ->get()
            ->first(fn (McpGrant $grant): bool => $grant->hasScope(McpGrant::SCOPE_PREVIEWS)
                && $grant->user instanceof User
                && $grant->sitesQuery()->whereKey($site->id)->exists()
                && Gate::forUser($grant->user)->allows('update', $site));
    }

    /** Returns null when the pull request isn't Pilot's, or the site hasn't let Pilot preview it. */
    public function startForPullRequest(Site $site, string $branch, int $number, ?string $author, ?string $headSha): ?PreviewRequest
    {
        if (! $this->isPilotAuthor($author) || $site->type !== 'github' || $site->git_provider !== 'github') {
            return null;
        }
        if ($branch === '' || $this->cleanup->isLongLivedBranch($site, $branch)) {
            return null;
        }
        // Pilot can still ask for this preview through the API; a pull request alone does not start one.
        if (! $site->preview_auto_start) {
            Log::info('Pilot pull request not previewed: the site starts previews by hand', ['site' => $site->slug, 'pull_request' => $number]);

            return null;
        }

        $grant = $this->connectionFor($site);
        if (! $grant instanceof McpGrant || ! $grant->user instanceof User) {
            return null;
        }

        // One site-wide lock, so two pull requests opened together can't both take the last preview slot or
        // build the same branch twice. A webhook waits for it rather than being dropped.
        try {
            $preview = null;
            Cache::lock("pilot-preview:{$site->id}", 120)->block(30, function () use (&$preview, $grant, $site, $branch, $number, $headSha): void {
                $preview = $this->startLocked($grant, $grant->user, $site, $branch, $number, $headSha);
            });

            return $preview;
        } catch (LockTimeoutException $e) {
            Log::warning('Pilot pull request not previewed: another preview change on the site took too long', ['site' => $site->slug, 'pull_request' => $number]);

            throw $e;
        }
    }

    public function start(PreviewRequest $preview, User $user): void
    {
        $env = $preview->environment;
        if ($preview->removed_at !== null || ! $env instanceof Environment || $env->trashed() || $env->status === 'deleting') {
            throw new PilotApiException('preview_removed', 'This preview was removed when its pull request closed.', 409);
        }

        $this->lifecycle->queueStart($env, $user, "Start preview of {$preview->branch} for Lifna Pilot");
    }

    private function startLocked(McpGrant $grant, User $user, Site $site, string $branch, int $number, ?string $headSha): ?PreviewRequest
    {
        $existing = Environment::query()
            ->where('site_id', $site->id)
            ->where('branch', $branch)
            ->where('status', '!=', 'deleting')
            ->first();

        if ($existing instanceof Environment && ! $existing->isPreview()) {
            return null;
        }

        if ($existing instanceof Environment) {
            $preview = PreviewRequest::live()->where('environment_id', $existing->id)->latest('id')->first()
                ?? PreviewRequest::create([
                    'site_id' => $site->id,
                    'environment_id' => $existing->id,
                    'user_id' => $user->id,
                    'mcp_grant_id' => $grant->id,
                    'branch' => $branch,
                    'created_environment' => false,
                ]);
            $preview->update(['pull_request_number' => $number, 'commit_sha' => $headSha]);
            $this->lifecycle->queueStart($existing, $user, "Start preview of {$branch} for Lifna Pilot's pull request #{$number}");

            return $preview;
        }

        if (! $site->canAddTestEnvironment()) {
            Log::info('Pilot pull request not previewed: site is at its preview limit', ['site' => $site->slug, 'pull_request' => $number]);

            return null;
        }

        $production = $site->productionEnvironment;
        $env = $this->environments->createPreviewEnvironment($site, $branch, $production instanceof Environment ? $production->slug : 'main');

        return PreviewRequest::create([
            'site_id' => $site->id,
            'environment_id' => $env->id,
            'user_id' => $user->id,
            'mcp_grant_id' => $grant->id,
            'branch' => $branch,
            'pull_request_number' => $number,
            'commit_sha' => $headSha,
            'created_environment' => true,
        ]);
    }
}
