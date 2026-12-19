<?php

declare(strict_types=1);

namespace App\Services;

use App\Jobs\ConnectRepositoryJob;
use App\Models\Action;
use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Links a GitHub repository to a site that was created from a starter. An empty
 * repository receives the site's current code; a repository that already has
 * code becomes the source for each environment's next deploy, once production
 * has been backed up.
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

        $onPod = Environment::query()->where('site_id', $site->id)->with('server')->get()->contains(fn (Environment $env): bool => ! ($env->server ?? Server::local())->isLocal());
        if ($site->hosting === 'dedicated' || $onPod) {
            return 'Connecting a repository is not available yet for sites on your own server.';
        }

        return null;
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

        $site->forceFill([...$connect, 'git_token' => $token])->save();

        $environments = Environment::query()
            ->where('site_id', $site->id)
            ->whereNotNull('server_path')
            ->get()
            ->sortBy(fn (Environment $env): string => ($env->isProduction() ? '0' : '1') . str_pad((string) $env->id, 10, '0', STR_PAD_LEFT))
            ->values();

        $repositoryWasEmpty = null;
        $pushed = [];
        $missing = [];
        $total = max(1, $environments->count());

        foreach ($environments as $index => $env) {
            $action->progress(10 + (int) (60 * $index / $total), "Connecting {$env->name}...");
            $result = $this->provisioner->connectRepository($env);
            if (! $result['success']) {
                $this->abandon($site, $action, "Could not connect {$env->name}: " . trim(mb_substr($result['output'], 0, 350)));

                return;
            }

            $repositoryWasEmpty ??= $result['branches'] === [];
            $branch = (string) ($env->branch ?: $site->git_default_branch);

            if ($repositoryWasEmpty) {
                if (in_array($branch, $pushed, true)) {
                    continue;
                }
                $push = $this->provisioner->runGitCommand($env, ['push', '--set-upstream', 'origin', $branch]);
                if (($push['success'] ?? false) !== true) {
                    $output = is_string($push['output'] ?? null) ? $push['output'] : '';
                    $this->abandon($site, $action, "Could not push {$env->name}'s code to {$repository}: " . trim(mb_substr($output, 0, 350)));

                    return;
                }
                $pushed[] = $branch;
                if ($env->isProduction()) {
                    $site->forceFill(['git_default_branch' => $branch])->save();
                }
            } elseif (! in_array($branch, $result['branches'], true)) {
                if ($env->isProduction()) {
                    $env->update(['branch' => $site->git_default_branch]);
                } else {
                    $missing[] = "{$env->name} ({$branch})";
                }
            }
        }

        $message = "Connected {$repository}.";
        if ($repositoryWasEmpty !== false) {
            $message .= ' The repository was empty, so Lifna pushed this site\'s code to it. Deploys now come from the repository.';
        } else {
            $message .= ' The next deploy of each environment will replace its code with the repository\'s.';
            $message .= $this->backUpProduction($site, $action);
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

    public function abandon(Site $site, Action $action, string $reason): void
    {
        $metadata = is_array($action->metadata) ? $action->metadata : [];
        $previous = $metadata['previous'] ?? null;
        if (is_array($previous)) {
            // Only sites without a repository get here, so there was never a token to restore.
            $site->forceFill([...$previous, 'git_token' => null])->save();
        }

        $action->fail($reason);
    }

    private function backUpProduction(Site $site, Action $action): string
    {
        $production = $site->productionEnvironment;
        $user = $action->user;
        if (! $production instanceof Environment || blank($production->server_path) || ! $user instanceof User) {
            return '';
        }

        $action->progress(80, "Backing up {$production->name}...");
        $backup = $this->backups->createManualBackup($site, $production, $user);

        return $backup->status === 'complete'
            ? " {$production->name} was backed up first (backup #{$backup->id})."
            : " The backup of {$production->name} failed, so take one before you deploy.";
    }
}
