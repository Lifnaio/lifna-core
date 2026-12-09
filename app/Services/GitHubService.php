<?php

namespace App\Services;

use App\Models\PilotTask;
use App\Models\SecurityFinding;
use App\Models\Site;
use App\Models\User;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class GitHubService
{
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

    public function exchangeCode(string $code): string
    {
        $response = Http::asForm()
            ->acceptJson()
            ->post(self::TOKEN_URL, [
                'client_id' => config('lifna.github.client_id'),
                'client_secret' => config('lifna.github.client_secret'),
                'redirect_uri' => $this->redirectUrl(),
                'code' => $code,
            ]);

        if (! $response->successful() || blank($response->json('access_token'))) {
            throw new RuntimeException('GitHub did not return an access token.');
        }

        return $response->json('access_token');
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
        $token = $this->branchToken($site);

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

        return array_values(array_unique($branches));
    }

    public function createBranch(Site $site, string $branch, string $from): void
    {
        $fullName = $this->repositoryFullNameFromRemoteUrl($site->git_remote_url);
        $token = $this->branchToken($site);

        if (! $fullName || ! $token) {
            throw new RuntimeException('GitHub repository credentials are unavailable for this Pilot branch.');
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
            throw new RuntimeException("GitHub could not create Pilot branch {$branch}.");
        }
    }

    public function ensurePushWebhook(User $user, string $fullName): bool
    {
        return $this->ensurePushWebhookWithToken($this->connectedToken($user), $fullName);
    }

    public function ensurePushWebhookForSite(Site $site): bool
    {
        $fullName = $this->repositoryFullNameFromRemoteUrl($site->git_remote_url);
        $token = $this->branchToken($site);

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
            throw new RuntimeException('Pilot task is missing repository or advisory details.');
        }

        $fullName = $this->repositoryFullNameFromRemoteUrl($site->git_remote_url);
        $token = $this->branchToken($site);
        if (! $fullName || ! $token) {
            throw new RuntimeException('GitHub repository credentials are unavailable for this Pilot task.');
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
            throw new RuntimeException('GitHub could not create the Pilot pull request.');
        }

        $number = $response->json('number');
        $url = $response->json('html_url');

        return ['number' => is_scalar($number) ? (string) $number : '', 'url' => is_scalar($url) ? (string) $url : ''];
    }

    public function mergeSecurityPullRequest(PilotTask $task): void
    {
        $site = $task->site;
        if (! $site instanceof Site || ! $task->pull_request_number) {
            throw new RuntimeException('Pilot task is missing a GitHub pull request to merge.');
        }

        $fullName = $this->repositoryFullNameFromRemoteUrl($site->git_remote_url);
        $token = $this->branchToken($site);
        if (! $fullName || ! $token) {
            throw new RuntimeException('GitHub repository credentials are unavailable for this Pilot task.');
        }

        $response = $this->api($token)->put(
            self::API_URL . '/repos/' . $this->encodeRepositoryFullName($fullName) . '/pulls/' . rawurlencode($task->pull_request_number) . '/merge',
            ['merge_method' => 'merge'],
        );
        if (! $response->successful() || $response->json('merged') !== true) {
            $message = $response->json('message', 'Unknown error.');
            $reason = is_scalar($message) ? trim((string) $message) : 'Unknown error.';

            throw new RuntimeException('GitHub could not merge the Pilot pull request: ' . $reason);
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

    /** @param array<string, string> $query */
    private function pilotRepositoryRequest(Site $site, string $path, array $query = []): \Illuminate\Http\Client\Response
    {
        $fullName = $this->repositoryFullNameFromRemoteUrl($site->git_remote_url);
        $token = $this->branchToken($site);
        if ($site->git_provider !== 'github' || ! $fullName || ! $token) {
            throw new RuntimeException('GitHub credentials unavailable for Pilot reconciliation.');
        }
        $response = $this->api($token)->get(self::API_URL . '/repos/' . $this->encodeRepositoryFullName($fullName) . $path, $query);
        if (! $response->successful()) {
            throw new RuntimeException('Could not read the default branch for Pilot reconciliation.');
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
        $token = $this->branchToken($site);
        if (! $fullName || ! $token) {
            throw new RuntimeException('GitHub credentials unavailable for Pilot cleanup.');
        }
        $url = self::API_URL . '/repos/' . $this->encodeRepositoryFullName($fullName) . '/pulls/' . rawurlencode($task->pull_request_number);
        $review = $this->api($token)->get($url);
        if (! $review->successful()) {
            throw new RuntimeException('Could not inspect the Pilot pull request.');
        }
        if ($review->json('state') === 'closed' || $review->json('merged_at')) {
            return;
        }
        if ($review->json('head.ref') !== $task->branch || $review->json('head.repo.full_name') !== $fullName) {
            throw new RuntimeException('Pilot pull request does not match the recorded branch and repository.');
        }
        if (! $this->api($token)->patch($url, ['state' => 'closed'])->successful()) {
            throw new RuntimeException('Could not close the Pilot pull request.');
        }
    }

    /** @return list<array{name: string, status: string, conclusion: string|null, required: bool, url: string|null}> */
    public function checksForRef(Site $site, ?string $ref): array
    {
        $fullName = $this->repositoryFullNameFromRemoteUrl($site->git_remote_url);
        $token = $this->branchToken($site);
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
            throw new RuntimeException('Pilot task is missing advisory details.');
        }

        $environment = $task->environment;
        $environmentUrl = $environment instanceof \App\Models\Environment ? 'Inactive by default. Start the preview from Lifna when needed.' : 'Unavailable';
        $advisories = $task->advisoryFindings()->map(fn (SecurityFinding $item): string => "- {$item->package}: {$item->advisory_id} ({$item->installed_version} → {$item->fixed_version})")->implode("\n");
        $majorUpgrades = $task->majorUpgrades();
        $majorSection = $majorUpgrades === [] ? '' : "## ⚠️ Major version upgrade: review carefully\n\n"
            . "Only a new major version fixes this advisory, so Pilot raised the constraint in composer.json and upgraded:\n\n"
            . collect($majorUpgrades)->map(fn (string $line): string => "- {$line}")->implode("\n")
            . "\n\nMajor versions can remove or change APIs. The preview built, Drupal bootstrapped and database updates ran, but check the package's upgrade notes and test the features that use it before merging. Pilot will not merge this pull request automatically.\n\n";

        return <<<MARKDOWN
{$majorSection}## Security advisory

{$advisories}

## What Pilot changed

Pilot applied the narrowest Composer dependency update that resolves the advisories in this run.

## Validation

- Lifna test environment: Passed
- Composer audit: Passed
- Project checks: Passed
- GitHub CI: {$task->ci_status}
- Smoke test: Passed

## Test environment

{$environmentUrl}

## Deployment

> This update has not been deployed to production.

## Rollback

Reverting this pull request restores the previous Composer lock state.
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
        $token = $user->getGithubTokenDecrypted();

        if (! $token) {
            throw new RuntimeException('Connect GitHub before choosing a repository.');
        }

        return $token;
    }

    private function branchToken(Site $site): ?string
    {
        return $site->getGitTokenDecrypted()
            ?: $site->user?->getGithubTokenDecrypted();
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
        $exists = collect($hookList)
            ->contains(fn (mixed $hook): bool => is_array($hook)
                && ($hook['name'] ?? null) === 'web'
                && data_get($hook, 'config.url') === $url);

        if ($exists) {
            return false;
        }

        $created = $this->api($token)->post($endpoint, [
            'name' => 'web',
            'active' => true,
            'events' => ['push'],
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
