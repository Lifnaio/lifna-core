<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\ConnectRepositoryJob;
use App\Models\Action;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Links a GitHub repository to a site that was created from a starter. Every
 * environment gets a verified backup before anything changes. An empty
 * repository receives the site's current code; a repository that already has
 * code becomes the source for each environment's next deploy. Any failure puts
 * the site's git settings, environment branches and checkouts back as they were.
 */
class RepositoryConnectionService
{
    public const string ACTION_TYPE = 'connect_repository';

    private const array GIT_FIELDS = [
        'type', 'git_provider', 'git_remote_url', 'github_installation_id', 'git_default_branch',
    ];

    public function __construct(
        private readonly GitHubService $github,
        private readonly SiteProvisioningService $provisioner,
        private readonly BackupService $backups,
    ) {}

    public function refusal(Site $site): ?string
    {
        if (filled($site->git_remote_url)) {
            return 'This site already deploys from a repository.';
        }

        if ($this->inProgress($site) instanceof Action) {
            return 'A repository is already being connected to this site.';
        }

        if ($this->deployInProgress($site)) {
            return 'A deploy is running on this site. Connect the repository once it has finished.';
        }

        return null;
    }

    /** True while any environment of the site is deploying or has a deploy waiting to start. */
    public function deployInProgress(Site $site): bool
    {
        if (Action::query()->where('site_id', $site->id)->where('type', 'deploy')->whereIn('status', ['pending', 'running'])->exists()) {
            return true;
        }

        return Environment::query()->where('site_id', $site->id)->where('status', 'deploying')->exists();
    }

    /** Deploys refuse to start while this is true, so nothing resets a checkout mid-connection. */
    public static function connectionInProgress(Site $site): bool
    {
        return Action::query()
            ->where('site_id', $site->id)
            ->where('type', self::ACTION_TYPE)
            ->whereIn('status', ['pending', 'running'])
            ->exists();
    }

    public function inProgress(Site $site): ?Action
    {
        return Action::query()
            ->where('site_id', $site->id)
            ->where('type', self::ACTION_TYPE)
            ->whereIn('status', ['pending', 'running'])
            ->latest('id')
            ->first();
    }

    public function connectGitHub(Site $site, User $user, string $fullName): Action
    {
        $refusal = $this->refusal($site);
        if ($refusal !== null) {
            throw new RuntimeException($refusal);
        }

        if (! $user->hasGithubConnection()) {
            throw new RuntimeException('Connect GitHub before choosing a repository.');
        }

        $repository = $this->github->repository($user, $fullName);

        $installationId = null;
        $token = $this->github->userToken($user);
        if ($this->github->usesGitHubApp()) {
            $installationId = $this->github->installationIdForRepository($repository['full_name']);
            if ($installationId === null) {
                throw new RuntimeException('Install the Lifna GitHub App on this repository first, then choose it again.');
            }
            // The App hands out per-repository tokens, so no account token is kept on the site.
            $token = null;
        }

        $action = app(ActionRecorder::class)->start(
            self::ACTION_TYPE,
            $site,
            null,
            $user,
            "Connecting {$repository['full_name']}",
        );
        $action->update([
            'status' => 'pending',
            'message' => "Connecting {$repository['full_name']} is queued.",
            'metadata' => [
                'repository' => $repository['full_name'],
                'previous' => $site->only(self::GIT_FIELDS),
                'connect' => [
                    'type' => 'github',
                    'git_provider' => 'github',
                    'git_remote_url' => $repository['clone_url'],
                    'github_installation_id' => $installationId,
                    'git_default_branch' => $repository['default_branch'],
                ],
            ],
        ]);

        // Only the legacy OAuth path has a token; it travels encrypted and never lands in action metadata.
        ConnectRepositoryJob::dispatch($site->id, $action->id, $token === null ? null : encrypt($token))
            ->onQueue('provisioning');

        return $action;
    }

    public function run(Site $site, Action $action, ?string $token = null): void
    {
        $metadata = is_array($action->metadata) ? $action->metadata : [];
        $repository = is_string($metadata['repository'] ?? null) ? $metadata['repository'] : 'the repository';
        $connect = is_array($metadata['connect'] ?? null) ? $metadata['connect'] : [];
        $action->update(['status' => 'running', 'started_at' => now()]);

        if ($this->deployInProgress($site)) {
            $action->fail('Nothing was changed: a deploy started on this site before the connection could. Connect the repository again once it has finished.');

            return;
        }

        $environments = Environment::query()
            ->where('site_id', $site->id)
            ->whereNotNull('server_path')
            ->get()
            ->sortBy(fn (Environment $env): string => ($env->isProduction() ? '0' : '1') . str_pad((string) $env->id, 10, '0', STR_PAD_LEFT))
            ->values();
        $total = max(1, $environments->count());

        $backups = [];
        foreach ($environments as $index => $env) {
            $action->progress(5 + (int) (25 * $index / $total), "Backing up {$env->name}...");
            $problem = $this->verifiedBackup($site, $env, $action, $backups);
            if ($problem !== null) {
                $action->fail("Nothing was changed: {$problem} Connect the repository again once a backup of {$env->name} completes and verifies.");

                return;
            }
        }

        $this->remember($action, [
            'backups' => $backups,
            'previous_branches' => $environments->mapWithKeys(fn (Environment $env): array => [(string) $env->id => $env->branch])->all(),
            'attempted' => [],
            'pushed' => [],
        ]);
        $site->forceFill([...$connect, 'git_token' => $token])->save();

        $repositoryWasEmpty = null;
        $pushed = [];
        $missing = [];

        foreach ($environments as $index => $env) {
            $action->progress(30 + (int) (40 * $index / $total), "Connecting {$env->name}...");
            $this->remember($action, ['attempted' => [...$this->remembered($action, 'attempted'), $env->id]]);
            $result = $this->provisioner->connectRepository($env);
            if (! $result['success']) {
                $sensitive = TenantGitMirror::sensitivePaths($result['output']);
                $this->abandon($site, $action, $sensitive !== []
                    ? "Nothing was pushed: {$env->name} has files that look like credentials or private data: " . implode(', ', array_slice($sensitive, 0, 10)) . (count($sensitive) > 10 ? ' and ' . (count($sensitive) - 10) . ' more' : '') . '. Remove them from the code and its git history, then connect again.'
                    : "Could not connect {$env->name}: " . trim(mb_substr($result['output'], 0, 350)));

                return;
            }

            $repositoryWasEmpty ??= $result['branches'] === [];
            $branch = (string) ($env->branch ?: $site->git_default_branch);

            if (! $repositoryWasEmpty && ! in_array($branch, $result['branches'], true)) {
                if ($env->isProduction()) {
                    $env->update(['branch' => $site->git_default_branch]);
                } else {
                    $missing[] = "{$env->name} ({$branch})";
                }
            }
        }

        // Nothing leaves Lifna until every environment has been committed and checked.
        if ($repositoryWasEmpty !== false) {
            foreach ($environments as $env) {
                $branch = (string) ($env->branch ?: $site->git_default_branch);
                if (in_array($branch, $pushed, true)) {
                    continue;
                }
                $action->progress(75, "Pushing {$env->name}...");
                $push = $this->provisioner->runGitCommand($env, ['push', '--set-upstream', 'origin', $branch]);
                if (($push['success'] ?? false) !== true) {
                    $output = is_string($push['output'] ?? null) ? $push['output'] : '';
                    $already = $pushed === [] ? '' : ' These branches were already pushed and are still in the repository: ' . implode(', ', $pushed) . '.';
                    $this->abandon($site, $action, "Could not push {$env->name}'s code to {$repository}: " . trim(mb_substr($output, 0, 350)) . $already);

                    return;
                }
                $pushed[] = $branch;
                $this->remember($action, ['pushed' => $pushed]);
                if ($env->isProduction()) {
                    $site->forceFill(['git_default_branch' => $branch])->save();
                }
            }
        }

        foreach ($environments as $env) {
            $this->provisioner->finishRepositoryConnection($env, rollBack: false);
        }

        $message = "Connected {$repository}. Every environment was backed up first.";
        if ($repositoryWasEmpty !== false) {
            $message .= ' The repository was empty, so Lifna pushed this site\'s code to it. Deploys now come from the repository.';
        } else {
            $message .= ' The next deploy of each environment will replace its code with the repository\'s.';
            if ($missing !== []) {
                $message .= ' These environments track a branch the repository does not have yet, so create it or change their branch before deploying: ' . implode(', ', $missing) . '.';
            }
        }

        try {
            $this->github->ensurePushWebhookForSite($site);
        } catch (\Throwable $e) {
            Log::warning('Could not configure GitHub push webhook after connecting a repository', [
                'site_id' => $site->id,
                'error' => $e->getMessage(),
            ]);
        }

        $action->succeed($message);
    }

    /**
     * Puts the site back as it was: git settings, each environment's branch, and the .git and
     * .gitignore of every checkout the connection touched.
     */
    public function abandon(Site $site, Action $action, string $reason): void
    {
        $metadata = is_array($action->metadata) ? $action->metadata : [];
        $previous = $metadata['previous'] ?? null;
        if (is_array($previous)) {
            // Only sites without a repository get here, so there was never a token to restore.
            $site->forceFill([...$previous, 'git_token' => null])->save();
        }

        $branches = is_array($metadata['previous_branches'] ?? null) ? $metadata['previous_branches'] : [];
        foreach ($branches as $id => $branch) {
            Environment::query()->whereKey((int) $id)->update(['branch' => $branch]);
        }

        $problems = [];
        foreach ($this->remembered($action, 'attempted') as $id) {
            $env = Environment::query()->find($id);
            if (! $env instanceof Environment) {
                continue;
            }
            try {
                $undo = $this->provisioner->finishRepositoryConnection($env, rollBack: true);
                if (! $undo['success']) {
                    $problems[] = "{$env->name}: " . trim(mb_substr($undo['output'], 0, 120));
                }
            } catch (\Throwable $e) {
                $problems[] = "{$env->name}: {$e->getMessage()}";
            }
        }
        if ($problems !== []) {
            Log::error('Could not roll back a repository connection on every environment', ['site_id' => $site->id, 'problems' => $problems]);
            $reason .= ' The site\'s settings were restored, but restoring the code checkout failed for ' . implode('; ', $problems) . '. Contact support before deploying.';
        } else {
            $reason .= ' The site was put back as it was.';
        }

        $action->fail($reason);
    }

    /**
     * @param  array<int|string, int>  $backups
     */
    private function verifiedBackup(Site $site, Environment $env, Action $action, array &$backups): ?string
    {
        $user = $action->user;
        try {
            $backup = $user instanceof User
                ? $this->backups->createManualBackup($site, $env, $user)
                : $this->backups->createPreDeployBackup($site, $env);
        } catch (\Throwable $e) {
            return "the backup of {$env->name} failed ({$e->getMessage()}).";
        }
        if ($backup->status !== 'complete') {
            return "the backup of {$env->name} did not complete.";
        }
        if ($backup->verified_at === null) {
            return "the backup of {$env->name} could not be verified.";
        }
        $backups[(string) $env->id] = $backup->id;

        return null;
    }

    /** @param array<string, mixed> $values */
    private function remember(Action $action, array $values): void
    {
        $action->update(['metadata' => [...(is_array($action->metadata) ? $action->metadata : []), ...$values]]);
    }

    /** @return list<int> */
    private function remembered(Action $action, string $key): array
    {
        $metadata = is_array($action->fresh()?->metadata) ? $action->fresh()->metadata : [];
        $values = is_array($metadata[$key] ?? null) ? $metadata[$key] : [];

        return array_values(array_map(intval(...), array_filter($values, is_numeric(...))));
    }
}
