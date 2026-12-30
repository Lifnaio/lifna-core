<?php

namespace App\Services;

use App\Models\PilotTask;
use App\Models\SecurityFinding;
use App\Models\Site;
use App\Models\User;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class GitHubService
{
    public function __construct(private readonly GitHubAppService $app) {}

    private const string AUTHORIZE_URL = 'https://github.com/login/oauth/authorize';

    private const string TOKEN_URL = 'https://github.com/login/oauth/access_token';

    private const string API_URL = 'https://api.github.com';

    public function isConfigured(): bool
    {
        return filled(config('lifna.github.client_id')) && filled(config('lifna.github.client_secret'));
    }

    public function authorizationUrl(string $state): string
    {
        return self::AUTHORIZE_URL . '?' . http_build_query([
            'client_id' => config('lifna.github.client_id'),
            'redirect_uri' => $this->redirectUrl(),
            'scope' => config('lifna.github.scope'),
            'state' => $state,
        ]);
    }

    /**
     * GitHub App user tokens expire (8h) and come with a refresh token; classic
     * OAuth App tokens don't, so both fields are optional.
     *
     * @return array{access_token: string, refresh_token: ?string, expires_at: ?\Illuminate\Support\Carbon}
     */
    public function exchangeCode(string $code): array
    {
        return $this->requestUserToken([
            'redirect_uri' => $this->redirectUrl(),
            'code' => $code,
        ]);
    }

    /**
     * @param  array<string, string>  $params
     * @return array{access_token: string, refresh_token: ?string, expires_at: ?\Illuminate\Support\Carbon}
     */
    private function requestUserToken(array $params): array
    {
        $response = Http::asForm()
            ->acceptJson()
            ->post(self::TOKEN_URL, [
                'client_id' => config('lifna.github.client_id'),
                'client_secret' => config('lifna.github.client_secret'),
                ...$params,
            ]);

        $token = $response->json('access_token');
        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw new RuntimeException('GitHub did not return an access token.');
        }

        $refresh = $response->json('refresh_token');
        $expiresIn = $response->json('expires_in');

        return [
            'access_token' => $token,
            'refresh_token' => is_string($refresh) && $refresh !== '' ? $refresh : null,
            'expires_at' => is_int($expiresIn) ? now()->addSeconds($expiresIn) : null,
        ];
    }

    public function installUrl(): ?string
    {
        return $this->app->isConfigured() ? $this->app->installUrl() : null;
    }

    public function usesGitHubApp(): bool
    {
        return $this->app->isConfigured();
    }

    /**
     * The credential Lifna uses for a site's repository. With the GitHub App
     * this is a one-hour token for that repository only; sites whose repo
     * doesn't have the App installed keep using the legacy OAuth token.
     * $readOnly narrows App tokens to contents:read; legacy tokens can't be narrowed.
     */
    public function siteToken(Site $site, bool $readOnly = false): ?string
    {
        $fullName = $this->repositoryFullNameFromRemoteUrl($site->git_remote_url);

        if ($fullName && $site->git_provider === 'github' && $this->app->isConfigured()) {
            $installationId = $this->installationIdForSite($site, $fullName);
            if ($installationId !== null) {
                try {
                    return $this->app->repositoryToken($installationId, $fullName, $readOnly);
                } catch (RuntimeException $e) {
                    // The App may have been uninstalled or the repo removed from it.
                    Log::warning('GitHub App token unavailable; falling back to the legacy token', [
                        'site' => $site->slug,
                        'error' => $e->getMessage(),
                    ]);
                    $site->forceFill(['github_installation_id' => null])->save();
                }
            }
        }

        $legacy = $site->getGitTokenDecrypted();
        if ($legacy) {
            return $legacy;
        }

        $user = $site->user;

        return $user instanceof User ? $this->userToken($user) : null;
    }

    public function installationIdForSite(Site $site, ?string $fullName = null): ?int
    {
        if ($site->github_installation_id) {
            return (int) $site->github_installation_id;
        }

        $fullName ??= $this->repositoryFullNameFromRemoteUrl($site->git_remote_url);
        if (! $fullName || ! $this->app->isConfigured()) {
            return null;
        }

        try {
            $installationId = $this->app->installationIdFor($fullName);
        } catch (RuntimeException $e) {
            Log::warning('GitHub App installation lookup failed', ['site' => $site->slug, 'error' => $e->getMessage()]);

            return null;
        }

        if ($installationId !== null) {
            $site->forceFill(['github_installation_id' => $installationId])->save();
        }

        return $installationId;
    }

    public function installationIdForRepository(string $fullName): ?int
    {
        return $this->app->isConfigured() ? $this->app->installationIdFor($fullName) : null;
    }

    public function fetchUser(string $token): array
    {
        $response = $this->api($token)->get(self::API_URL . '/user');

        if (! $response->successful()) {
            throw new RuntimeException('Could not read your GitHub account.');
        }

        return $response->json();
    }

    public function fetchVerifiedEmail(string $token, array $githubUser): ?string
    {
        if (filled($githubUser['email'] ?? null)) {
            return $githubUser['email'];
        }

        $response = $this->api($token)->get(self::API_URL . '/user/emails');

        if (! $response->successful()) {
            return null;
        }

        $emails = collect($response->json())
            ->filter(fn ($email): bool => is_array($email) && filled($email['email'] ?? null) && ($email['verified'] ?? false));

        $email = ($emails->first(fn ($email): mixed => $email['primary'] ?? false) ?? $emails->first())['email'] ?? null;

        return $email ?: null;
    }

    public function repositories(User $user): array
    {
        $response = $this->api($this->connectedToken($user))
            ->get(self::API_URL . '/user/repos', [
                'affiliation' => 'owner,collaborator,organization_member',
                'per_page' => 100,
                'sort' => 'updated',
                'direction' => 'desc',
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('Could not read your GitHub repositories.');
        }

        return collect($response->json())
            ->filter(fn ($repo): bool => is_array($repo) && filled($repo['full_name'] ?? null))
            ->map(fn (array $repo): array => $this->normaliseRepository($repo))
            ->values()
            ->all();
    }

    public function repository(User $user, string $fullName): array
    {
        $response = $this->api($this->connectedToken($user))
            ->get(self::API_URL . '/repos/' . $this->encodeRepositoryFullName($fullName));

        if (! $response->successful() || blank($response->json('full_name'))) {
            throw new RuntimeException('Could not read that GitHub repository.');
        }

        return $this->normaliseRepository($response->json());
    }

    public function branches(Site $site): array
    {
        $fullName = $this->repositoryFullNameFromRemoteUrl($site->git_remote_url);
        $token = $this->siteToken($site);

        if (! $fullName || ! $token) {
            throw new RuntimeException('Could not read GitHub branches for this site.');
        }

        $branches = [];
        $page = 1;

        do {
            $response = $this->api($token)
                ->get(self::API_URL . '/repos/' . $this->encodeRepositoryFullName($fullName) . '/branches', [
                    'per_page' => 100,
                    'page' => $page,
                ]);

            if (! $response->successful()) {
                throw new RuntimeException('Could not read GitHub branches for this site.');
            }

            $pageBranches = collect($response->json())
                ->filter(fn ($branch): bool => is_array($branch) && filled($branch['name'] ?? null))
                ->pluck('name')
                ->all();

            $branches = array_merge($branches, $pageBranches);
            $page++;
        } while (count($pageBranches) === 100 && $page <= 10);

        sort($branches);

        return array_values(array_unique(array_filter($branches, is_string(...))));
    }

    /**
     * Pull requests opened from $branch in the site's own repository (not forks), newest first.
     *
     * @return list<array{number: int, state: string, merged_at: ?string, closed_at: ?string, head_sha: ?string}>
     */
    public function pullRequestsForBranch(Site $site, string $branch, ?string $token = null): array
    {
        $fullName = $this->repositoryFullNameFromRemoteUrl($site->git_remote_url);
        $token ??= $this->siteToken($site);
        if ($site->git_provider !== 'github' || ! $fullName || ! $token) {
            throw new RuntimeException('GitHub credentials unavailable for this site.');
        }

        $owner = explode('/', $fullName)[0];
        $response = $this->api($token)->get(self::API_URL . '/repos/' . $this->encodeRepositoryFullName($fullName) . '/pulls', [
            'state' => 'all',
            'head' => $owner . ':' . $branch,
            'sort' => 'updated',
            'direction' => 'desc',
            'per_page' => 30,
        ]);
        if (! $response->successful()) {
            throw new RuntimeException('Could not read pull requests for this site (HTTP ' . $response->status() . ').');
        }

        $pulls = $response->json();

        return array_values(collect(is_array($pulls) ? $pulls : [])
            ->filter(fn (mixed $pull): bool => is_array($pull) && is_int($pull['number'] ?? null) && data_get($pull, 'head.ref') === $branch)
            ->map(fn (array $pull): array => [
                'number' => $pull['number'],
                'state' => (string) ($pull['state'] ?? ''),
                'merged_at' => is_string($pull['merged_at'] ?? null) ? $pull['merged_at'] : null,
                'closed_at' => is_string($pull['closed_at'] ?? null) ? $pull['closed_at'] : null,
                'head_sha' => is_string(data_get($pull, 'head.sha')) ? data_get($pull, 'head.sha') : null,
            ])
            ->all());
    }

    /**
     * A Lifna GitHub App token with only $permissions on the site's repository.
     * Null when the App isn't installed there or hasn't been granted them, so
     * anything posted with it always appears as Lifna, never as the customer.
     *
     * @param  array<string, string>  $permissions
     */
    public function siteAppToken(Site $site, array $permissions): ?string
    {
        $fullName = $this->repositoryFullNameFromRemoteUrl($site->git_remote_url);
        if (! $fullName || $site->git_provider !== 'github' || ! $this->app->isConfigured()) {
            return null;
        }

        $installationId = $this->installationIdForSite($site, $fullName);
        if ($installationId === null) {
            return null;
        }

        // An installation that hasn't accepted a new permission refuses every request for it until it does.
        $refusedKey = 'lifna:github-app-refused:' . $installationId . ':' . strtolower($fullName) . ':' . md5((string) json_encode($permissions));
        if (Cache::has($refusedKey)) {
            return null;
        }

        try {
            return $this->app->scopedToken($installationId, $fullName, $permissions);
        } catch (RuntimeException $e) {
            Log::info('GitHub App token refused for these permissions', [
                'site' => $site->slug,
                'permissions' => $permissions,
                'error' => $e->getMessage(),
            ]);
            Cache::put($refusedKey, true, now()->addHour());

            return null;
        }
    }

    /**
     * Edits the pull request comment that carries $marker, or posts one when
     * there is none and $create is true. Only the App's own comments are
     * edited, so a person quoting the marker keeps their comment.
     */
    public function upsertPullRequestComment(Site $site, string $token, int $number, string $marker, string $body, bool $create = true): void
    {
        $fullName = $this->repositoryFullNameFromRemoteUrl($site->git_remote_url);
        if (! $fullName) {
            throw new RuntimeException('This site has no GitHub repository.');
        }

        $endpoint = self::API_URL . '/repos/' . $this->encodeRepositoryFullName($fullName) . '/issues/' . $number . '/comments';
        $existingId = null;
        $page = 1;

        do {
            $response = $this->api($token)->get($endpoint, ['per_page' => 100, 'page' => $page]);
            if (! $response->successful()) {
                throw new RuntimeException('Could not read pull request comments (HTTP ' . $response->status() . ').');
            }

            $comments = $response->json();
            $comments = is_array($comments) ? $comments : [];
            foreach ($comments as $comment) {
                if (is_array($comment) && data_get($comment, 'user.type') === 'Bot' && is_string($comment['body'] ?? null) && str_contains($comment['body'], $marker) && is_int($comment['id'] ?? null)) {
                    $existingId = $comment['id'];
                    break 2;
                }
            }
            $page++;
        } while (count($comments) === 100 && $page <= 10);

        if ($existingId !== null) {
            $response = $this->api($token)->patch(self::API_URL . '/repos/' . $this->encodeRepositoryFullName($fullName) . '/issues/comments/' . $existingId, ['body' => $body]);
        } elseif ($create) {
            $response = $this->api($token)->post($endpoint, ['body' => $body]);
        } else {
            return;
        }

        if (! $response->successful()) {
            throw new RuntimeException('Could not save the pull request comment (HTTP ' . $response->status() . ').');
        }
    }

    /** @param  'pending'|'success'|'failure'|'error'  $state */
    public function createCommitStatus(Site $site, string $token, string $sha, string $state, string $description, ?string $targetUrl, string $context = 'Lifna'): void
    {
        $fullName = $this->repositoryFullNameFromRemoteUrl($site->git_remote_url);
        if (! $fullName) {
            throw new RuntimeException('This site has no GitHub repository.');
        }

        $response = $this->api($token)->post(self::API_URL . '/repos/' . $this->encodeRepositoryFullName($fullName) . '/statuses/' . rawurlencode($sha), array_filter([
            'state' => $state,
            'description' => mb_substr($description, 0, 140),
            'target_url' => $targetUrl,
            'context' => $context,
        ], fn (?string $value): bool => $value !== null));

        if (! $response->successful()) {
            throw new RuntimeException('Could not set the commit status (HTTP ' . $response->status() . ').');
        }
    }

    public function createBranch(Site $site, string $branch, string $from): void
    {
        $fullName = $this->repositoryFullNameFromRemoteUrl($site->git_remote_url);
        $token = $this->siteToken($site);

        if (! $fullName || ! $token) {
            throw new RuntimeException('GitHub repository credentials are unavailable for this security update branch.');
        }

        $encoded = $this->encodeRepositoryFullName($fullName);
        $existing = $this->api($token)->get(self::API_URL . "/repos/{$encoded}/git/ref/heads/" . rawurlencode($branch));
        if ($existing->successful()) {
            return;
        }

        $source = $this->api($token)->get(self::API_URL . "/repos/{$encoded}/git/ref/heads/" . rawurlencode($from));
        if (! $source->successful() || blank($source->json('object.sha'))) {
            throw new RuntimeException("GitHub source branch {$from} could not be read.");
        }

        $created = $this->api($token)->post(self::API_URL . "/repos/{$encoded}/git/refs", [
            'ref' => 'refs/heads/' . $branch,
            'sha' => $source->json('object.sha'),
        ]);

        if (! $created->successful()) {
            throw new RuntimeException("GitHub could not create security update branch {$branch}.");
        }
    }

    public function ensurePushWebhook(User $user, string $fullName): bool
    {
        // The App's own webhook already delivers pushes for repos it's installed on.
        if ($this->app->isConfigured() && $this->app->installationIdFor($fullName) !== null) {
            return true;
        }

        return $this->ensurePushWebhookWithToken($this->connectedToken($user), $fullName);
    }

    public function ensurePushWebhookForSite(Site $site): bool
    {
        $fullName = $this->repositoryFullNameFromRemoteUrl($site->git_remote_url);
        if ($fullName && $this->installationIdForSite($site, $fullName) !== null) {
            return true;
        }

        $token = $this->siteToken($site);

        if (! $fullName || ! $token) {
            return false;
        }

        return $this->ensurePushWebhookWithToken($token, $fullName);
    }

    /** @return array{number: string, url: string} */
    public function createSecurityPullRequest(PilotTask $task): array
    {
        $site = $task->site;
        $finding = $task->advisoryFindings()->first();
        if (! $site instanceof Site || ! $finding instanceof SecurityFinding) {
            throw new RuntimeException('Security update run is missing repository or advisory details.');
        }

        $fullName = $this->repositoryFullNameFromRemoteUrl($site->git_remote_url);
        $token = $this->siteToken($site);
        if (! $fullName || ! $token) {
            throw new RuntimeException('GitHub repository credentials are unavailable for this security update run.');
        }

        $existing = $this->api($token)->get(self::API_URL . '/repos/' . $this->encodeRepositoryFullName($fullName) . '/pulls', [
            'head' => $fullName . ':' . $task->branch,
            'state' => 'open',
        ]);
        if ($existing->successful() && filled($existing->json('0.number'))) {
            $number = $existing->json('0.number');
            $url = $existing->json('0.html_url');

            return ['number' => is_scalar($number) ? (string) $number : '', 'url' => is_scalar($url) ? (string) $url : ''];
        }

        $response = $this->api($token)->post(self::API_URL . '/repos/' . $this->encodeRepositoryFullName($fullName) . '/pulls', [
            'title' => ($task->majorUpgrades() !== [] ? '⚠️ Major upgrade — Security: update ' : 'Security: update ') . $task->advisoryFindings()->pluck('package')->unique()->implode(', '),
            'head' => $task->branch,
            'base' => $site->git_default_branch,
            'body' => $this->securityPullRequestBody($task),
        ]);
        if (! $response->successful()) {
            throw new RuntimeException('GitHub could not create the security update pull request.');
        }

        $number = $response->json('number');
        $url = $response->json('html_url');

        return ['number' => is_scalar($number) ? (string) $number : '', 'url' => is_scalar($url) ? (string) $url : ''];
    }

    public function mergeSecurityPullRequest(PilotTask $task): void
    {
        $site = $task->site;
        if (! $site instanceof Site || ! $task->pull_request_number) {
            throw new RuntimeException('Security update run is missing a GitHub pull request to merge.');
        }

        $fullName = $this->repositoryFullNameFromRemoteUrl($site->git_remote_url);
        $token = $this->siteToken($site);
        if (! $fullName || ! $token) {
            throw new RuntimeException('GitHub repository credentials are unavailable for this security update run.');
        }

        $response = $this->api($token)->put(
            self::API_URL . '/repos/' . $this->encodeRepositoryFullName($fullName) . '/pulls/' . rawurlencode($task->pull_request_number) . '/merge',
            ['merge_method' => 'merge'],
        );
        if (! $response->successful() || $response->json('merged') !== true) {
            $message = $response->json('message', 'Unknown error.');
            $reason = is_scalar($message) ? trim((string) $message) : 'Unknown error.';

            throw new RuntimeException('GitHub could not merge the security update pull request: ' . $reason);
        }
    }

    public function defaultBranchCommit(Site $site): string
    {
        $response = $this->pilotRepositoryRequest($site, '/commits/' . rawurlencode($site->git_default_branch ?: 'main'));
        $sha = $response->json('sha');
        if (! is_string($sha) || ! preg_match('/^[a-f0-9]{40}$/i', $sha)) {
            throw new RuntimeException('GitHub did not return a valid default branch commit.');
        }

        return $sha;
    }

    public function composerLockAtCommit(Site $site, string $sha): string
    {
        $response = $this->pilotRepositoryRequest($site, '/contents/composer.lock', ['ref' => $sha]);
        $content = $response->json('content');
        $decoded = is_string($content) && $response->json('encoding') === 'base64'
            ? base64_decode(str_replace(["\n", "\r"], '', $content), true)
            : false;
        if (! is_string($decoded) || $decoded === '') {
            throw new RuntimeException('Cannot read composer.lock at the default branch commit.');
        }

        return $decoded;
    }

    /** Null when the file does not exist at that commit. */
    public function fileAtCommit(Site $site, string $path, string $sha): ?string
    {
        $encodedPath = implode('/', array_map(rawurlencode(...), explode('/', $path)));
        // GitHub leaves the content out of its JSON answer above 1 MB, which npm lockfiles often pass.
        $response = $this->pilotRepositoryRequest($site, '/contents/' . $encodedPath, ['ref' => $sha], 'application/vnd.github.raw+json', allowMissing: true);

        return $response->notFound() ? null : $response->body();
    }

    /** @param array<string, string> $query */
    private function pilotRepositoryRequest(Site $site, string $path, array $query = [], string $accept = 'application/json', bool $allowMissing = false): \Illuminate\Http\Client\Response
    {
        $fullName = $this->repositoryFullNameFromRemoteUrl($site->git_remote_url);
        $token = $this->siteToken($site);
        if ($site->git_provider !== 'github' || ! $fullName || ! $token) {
            throw new RuntimeException('GitHub credentials unavailable for security update reconciliation.');
        }
        $response = $this->api($token)->accept($accept)->get(self::API_URL . '/repos/' . $this->encodeRepositoryFullName($fullName) . $path, $query);
        if (! $response->successful() && ! ($allowMissing && $response->notFound())) {
            throw new RuntimeException('Could not read the default branch for security update reconciliation.');
        }

        return $response;
    }

    public function closeSecurityPullRequest(PilotTask $task): void
    {
        if (! $task->pull_request_number) {
            return;
        }
        $site = $task->site;
        if (! $site instanceof Site || $site->git_provider !== 'github') {
            return;
        }
        $fullName = $this->repositoryFullNameFromRemoteUrl($site->git_remote_url);
        $token = $this->siteToken($site);
        if (! $fullName || ! $token) {
            throw new RuntimeException('GitHub credentials unavailable for security update cleanup.');
        }
        $url = self::API_URL . '/repos/' . $this->encodeRepositoryFullName($fullName) . '/pulls/' . rawurlencode($task->pull_request_number);
        $review = $this->api($token)->get($url);
        if (! $review->successful()) {
            throw new RuntimeException('Could not inspect the security update pull request.');
        }
        if ($review->json('state') === 'closed' || $review->json('merged_at')) {
            return;
        }
        if ($review->json('head.ref') !== $task->branch || $review->json('head.repo.full_name') !== $fullName) {
            throw new RuntimeException('Security update pull request does not match the recorded branch and repository.');
        }
        if (! $this->api($token)->patch($url, ['state' => 'closed'])->successful()) {
            throw new RuntimeException('Could not close the security update pull request.');
        }
    }

    /** @return list<array{name: string, status: string, conclusion: string|null, required: bool, url: string|null}> */
    public function checksForRef(Site $site, ?string $ref): array
    {
        $fullName = $this->repositoryFullNameFromRemoteUrl($site->git_remote_url);
        $token = $this->siteToken($site);
        if (! $fullName || ! $token || ! $ref) {
            return [];
        }

        $response = $this->api($token)->get(self::API_URL . '/repos/' . $this->encodeRepositoryFullName($fullName) . '/commits/' . rawurlencode($ref) . '/check-runs');
        if (! $response->successful()) {
            throw new RuntimeException('GitHub check runs could not be read.');
        }

        $runs = $response->json('check_runs', []);
        $checks = [];
        foreach (is_array($runs) ? $runs : [] as $check) {
            if (! is_array($check)) {
                continue;
            }
            if (blank($check['name'] ?? null)) {
                continue;
            }
            if (blank($check['status'] ?? null)) {
                continue;
            }
            $checks[] = [
                'name' => is_scalar($check['name']) ? (string) $check['name'] : '',
                'status' => is_scalar($check['status']) ? (string) $check['status'] : '',
                'conclusion' => is_string($check['conclusion'] ?? null) ? $check['conclusion'] : null,
                'required' => true,
                'url' => is_string($check['html_url'] ?? null) ? $check['html_url'] : null,
            ];
        }

        return $checks;
    }

    private function securityPullRequestBody(PilotTask $task): string
    {
        $finding = $task->advisoryFindings()->first();
        if (! $finding instanceof SecurityFinding) {
            throw new RuntimeException('Security update run is missing advisory details.');
        }

        $environment = $task->environment;
        $environmentUrl = $environment instanceof \App\Models\Environment ? 'Inactive by default. Start the preview from Lifna when needed.' : 'Unavailable';
        $advisories = $task->advisoryFindings()->map(fn (SecurityFinding $item): string => "- {$item->package}: {$item->advisory_id} ({$item->installed_version} → {$item->fixed_version})" . ($item->isJavaScript() ? ' in ' . implode(', ', $item->lockfilePaths()) : ''))->implode("\n");
        $javascript = $task->fixesJavaScript();
        $changed = $javascript
            ? 'Lifna updated the vulnerable npm and Yarn packages in the lockfiles listed above, within the version ranges package.json already allows. Install scripts did not run. If a theme or module commits built assets, rebuild them before deploying.'
            : 'Lifna applied the narrowest Composer dependency update that resolves the advisories in this run.';
        $auditLine = $javascript ? 'npm advisory audit' : 'Composer audit';
        $rollback = $javascript ? 'Reverting this pull request restores the previous lockfiles.' : 'Reverting this pull request restores the previous Composer lock state.';
        $majorUpgrades = $task->majorUpgrades();
        $majorSection = $majorUpgrades === [] ? '' : "## ⚠️ Major version upgrade: review carefully\n\n"
            . "Only a new major version fixes this advisory, so Lifna raised the constraint in composer.json and upgraded:\n\n"
            . collect($majorUpgrades)->map(fn (string $line): string => "- {$line}")->implode("\n")
            . "\n\nMajor versions can remove or change APIs. The preview built, Drupal bootstrapped and database updates ran, but check the package's upgrade notes and test the features that use it before merging. Lifna will not merge this pull request automatically.\n\n";

        return <<<MARKDOWN
{$majorSection}## Security advisory

{$advisories}

## What Lifna changed

{$changed}

## Validation

- Lifna test environment: Passed
- {$auditLine}: Passed
- Project checks: Passed
- GitHub CI: {$task->ci_status}
- Smoke test: Passed

## Test environment

{$environmentUrl}

## Deployment

> This update has not been deployed to production.

## Rollback

{$rollback}
MARKDOWN;
    }

    private function redirectUrl(): string
    {
        return config('lifna.github.redirect_url') ?: route('github.callback');
    }

    private function api(string $token): PendingRequest
    {
        return Http::withToken($token)
            ->acceptJson()
            ->withHeaders([
                'X-GitHub-Api-Version' => '2022-11-28',
                'User-Agent' => config('app.name', 'Lifna'),
            ]);
    }

    private function connectedToken(User $user): string
    {
        $token = $this->userToken($user);

        if (! $token) {
            throw new RuntimeException('Connect GitHub before choosing a repository.');
        }

        return $token;
    }

    /** The user's own GitHub token, refreshed first if it has expired. */
    public function userToken(User $user): ?string
    {
        $token = $user->getGithubTokenDecrypted();
        $expiresAt = $user->github_token_expires_at;

        if (! $token || ! $expiresAt instanceof \DateTimeInterface || $expiresAt > now()->addMinutes(5)) {
            return $token;
        }

        $refresh = $user->getGithubRefreshTokenDecrypted();
        if (! $refresh) {
            return null;
        }

        try {
            $tokens = $this->requestUserToken(['grant_type' => 'refresh_token', 'refresh_token' => $refresh]);
        } catch (RuntimeException) {
            return null;
        }

        $user->forceFill([
            'github_token' => $tokens['access_token'],
            'github_refresh_token' => $tokens['refresh_token'] ?? $refresh,
            'github_token_expires_at' => $tokens['expires_at'],
        ])->save();

        return $tokens['access_token'];
    }

    private function normaliseRepository(array $repo): array
    {
        $fullName = $repo['full_name'];

        return [
            'full_name' => $fullName,
            'clone_url' => $repo['clone_url'] ?? "https://github.com/{$fullName}.git",
            'default_branch' => $repo['default_branch'] ?? 'main',
            'private' => (bool) ($repo['private'] ?? false),
            'pushed_at' => $repo['pushed_at'] ?? null,
        ];
    }

    private function encodeRepositoryFullName(string $fullName): string
    {
        return collect(explode('/', $fullName))
            ->map(fn ($part): string => rawurlencode($part))
            ->implode('/');
    }

    private function repositoryFullNameFromRemoteUrl(?string $remoteUrl): ?string
    {
        if (blank($remoteUrl)) {
            return null;
        }

        if (preg_match('/github\.com[:\/]([^\/:]+\/[^\/]+?)(?:\.git)?$/', $remoteUrl, $matches)) {
            return preg_replace('/\.git$/', '', $matches[1]);
        }

        return null;
    }

    private function ensurePushWebhookWithToken(string $token, string $fullName): bool
    {
        $secret = config('lifna.github.webhook_secret');
        if (blank($secret)) {
            return false;
        }

        $url = route('api.github.webhook');
        $endpoint = self::API_URL . '/repos/' . $this->encodeRepositoryFullName($fullName) . '/hooks';
        $hooks = $this->api($token)->get($endpoint, ['per_page' => 100]);

        if (! $hooks->successful()) {
            throw new RuntimeException('Could not inspect GitHub repository webhooks.');
        }

        $hookPayload = $hooks->json();
        $hookList = is_array($hookPayload) ? $hookPayload : [];
        $existing = collect($hookList)
            ->first(fn (mixed $hook): bool => is_array($hook)
                && ($hook['name'] ?? null) === 'web'
                && data_get($hook, 'config.url') === $url);

        if (is_array($existing)) {
            // Hooks made before merged pull requests cleaned up test sites only send pushes.
            $events = (array) ($existing['events'] ?? []);
            $hookId = $existing['id'] ?? null;
            if (is_int($hookId) && ! in_array('pull_request', $events, true) && ! in_array('*', $events, true)) {
                $updated = $this->api($token)->patch($endpoint . '/' . $hookId, ['add_events' => ['pull_request']]);
                if (! $updated->successful()) {
                    throw new RuntimeException('Could not add pull request events to the GitHub webhook.');
                }

                return true;
            }

            return false;
        }

        $created = $this->api($token)->post($endpoint, [
            'name' => 'web',
            'active' => true,
            'events' => ['push', 'pull_request'],
            'config' => [
                'url' => $url,
                'content_type' => 'json',
                'secret' => $secret,
                'insecure_ssl' => '0',
            ],
        ]);

        if (! $created->successful()) {
            throw new RuntimeException('Could not configure the GitHub push webhook.');
        }

        return true;
    }
}
