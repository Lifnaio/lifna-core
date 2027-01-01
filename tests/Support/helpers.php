<?php

// Helpers used by more than one test file. CI runs the files in separate parts, so a helper left in one test file
// is undefined in the others.

use App\Enums\PilotTaskState;
use App\Jobs\PreparePilotSecurityUpdateJob;
use App\Models\Environment;
use App\Models\PilotTask;
use App\Models\SecurityFinding;
use App\Models\Site;
use App\Models\User;
use App\Services\BackupService;
use App\Services\PilotSecurityService;
use App\Services\Repositories\RepositoryProvider;
use App\Services\Repositories\RepositoryProviderFactory;
use App\Services\SiteProvisioningService;

function runPilotPreparation(PilotTask $task): void
{
    app(PreparePilotSecurityUpdateJob::class, ['taskId' => $task->id])->handle(app(RepositoryProviderFactory::class), app(SiteProvisioningService::class), app(BackupService::class));
}

function pilotSecurityTask(Site $site): PilotTask
{
    $audit = $site->securityAudits()->create([
        'status' => 'findings_detected',
        'started_at' => now(),
        'completed_at' => now(),
    ]);
    $finding = SecurityFinding::create([
        'site_id' => $site->id,
        'security_audit_id' => $audit->id,
        'package' => 'drupal/core',
        'advisory_id' => 'SA-CORE-2026-001',
        'title' => 'Drupal core security update',
        'severity' => 'high',
        'installed_version' => '11.2.0',
        'status' => 'actionable',
        'detected_at' => now(),
    ]);

    return PilotTask::create([
        'site_id' => $site->id,
        'type' => 'security_update',
        'security_finding_id' => $finding->id,
        'state' => PilotTaskState::Detected,
        'branch' => PilotSecurityService::branchName($finding->package, $finding->advisory_id),
    ]);
}

function fakeProviderFactory(RepositoryProvider $provider): RepositoryProviderFactory
{
    return new class($provider) extends RepositoryProviderFactory
    {
        public function __construct(private readonly RepositoryProvider $provider) {}

        public function for(Site $site): RepositoryProvider
        {
            return $this->provider;
        }
    };
}

function fakeRepositoryProvider(array $checks = [], ?array $review = null, string $name = 'fake'): RepositoryProvider
{
    return new class($checks, $review, $name) implements RepositoryProvider
    {
        public array $createdBranches = [];

        public function __construct(public array $checks, private readonly ?array $review, private readonly string $name) {}

        public function name(): string
        {
            return $this->name;
        }

        public function branchExists(Site $site, string $branch): bool
        {
            return in_array($branch, $this->createdBranches, true);
        }

        public function createBranch(Site $site, string $branch, string $from): void
        {
            if (! $this->branchExists($site, $branch)) {
                $this->createdBranches[] = $branch;
            }
        }

        public function openReview(PilotTask $task): ?array
        {
            return $this->review;
        }

        public function checks(PilotTask $task): array
        {
            return $this->checks;
        }
    };
}

function fakePilotProvisioner(bool $environmentBuilds = true, string $configStatusOutput = '[]', bool $alreadyCommitted = false, ?array $audit = null, array $configSnapshotSequence = [], bool $updbSucceeds = true, string $updateStatusOutput = '[success] No database updates required.', ?array $show = null, array $auditSequence = [], array $showSequence = [], bool $majorUpdateSucceeds = true, array $composerJson = ['require' => []], string $dependsOutput = '', string $buildFailure = 'Build container failed.', string $whyNotOutput = 'drupal/symfony_mailer 1.6.0 requires phpmailer/phpmailer (^6.9)', array $commandOutputs = []): SiteProvisioningService
{
    return new class($environmentBuilds, $configStatusOutput, $alreadyCommitted, $audit, $configSnapshotSequence, $updbSucceeds, $updateStatusOutput, $show, $auditSequence, $showSequence, $majorUpdateSucceeds, $composerJson, $dependsOutput, $buildFailure, $whyNotOutput, $commandOutputs) extends App\Services\MockSiteProvisioningService
    {
        public array $composerUpdates = [];

        public array $constraintUpdates = [];

        public array $gitCommands = [];

        public array $buildCommands = [];

        public function __construct(private readonly bool $environmentBuilds, private readonly string $configStatusOutput, private readonly bool $alreadyCommitted, private readonly ?array $audit, private array $configSnapshotSequence, private readonly bool $updbSucceeds, private readonly string $updateStatusOutput, private readonly ?array $show, private array $auditSequence, private array $showSequence, private readonly bool $majorUpdateSucceeds, private readonly array $composerJson, private readonly string $dependsOutput, private readonly string $buildFailure, private readonly string $whyNotOutput, private readonly array $commandOutputs) {}

        public function runDrushCommand(Environment $env, string $command): array
        {
            if ($command === 'updb -y' && ! $this->updbSucceeds) {
                return ['success' => false, 'output' => 'Update failed: system_post_update_example', 'exit_code' => 1];
            }

            return parent::runDrushCommand($env, $command);
        }

        public function runComposerAudit(Environment $env): array
        {
            if ($this->auditSequence !== []) {
                return array_shift($this->auditSequence);
            }

            return $this->audit ?? ['success' => true, 'output' => '{"advisories":[]}', 'exit_code' => 0, 'error_output' => ''];
        }

        public function createEnvironment(Site $site, Environment $env): bool
        {
            if (! $this->environmentBuilds) {
                $env->update(['status' => 'failed', 'health_message' => $this->buildFailure]);

                return false;
            }

            $env->update(['status' => 'active', 'health_ok' => true]);

            return true;
        }

        public function runComposerUpdate(Environment $env, array $packages): array
        {
            $this->composerUpdates[] = $packages;
            if (! $this->majorUpdateSucceeds && $this->constraintUpdates !== []) {
                return ['success' => false, 'output' => 'Your requirements could not be resolved to an installable set of packages.', 'exit_code' => 2];
            }

            return ['success' => true, 'output' => 'Updated ' . implode(', ', $packages), 'exit_code' => 0];
        }

        public function runBuildCommand(Environment $env, string $command): array
        {
            $this->buildCommands[] = $command;
            foreach ($this->commandOutputs as $start => $output) {
                if (str_starts_with($command, (string) $start)) {
                    return ['success' => true, 'output' => is_string($output) ? $output : json_encode($output), 'exit_code' => 0];
                }
            }
            if (str_starts_with($command, 'vendor/bin/drush updatedb:status')) {
                return ['success' => true, 'output' => $this->updateStatusOutput, 'exit_code' => 0];
            }

            if (str_contains($command, 'FROM {config}')) {
                $snapshot = $this->configSnapshotSequence !== [] ? array_shift($this->configSnapshotSequence) : ['system.site' => 'name: Site'];
                if (is_array($snapshot)) {
                    $snapshot = collect($snapshot)->map(fn (string $content, string $name): string => sha1($content) . "  {$name}")->implode("\n");
                }

                return ['success' => $snapshot !== '', 'output' => $snapshot, 'exit_code' => $snapshot !== '' ? 0 : 1];
            }

            if (str_starts_with($command, 'composer show') && $this->showSequence !== []) {
                $show = count($this->showSequence) > 1 ? array_shift($this->showSequence) : $this->showSequence[0];

                return ['success' => true, 'output' => json_encode($show), 'exit_code' => 0];
            }

            if (str_starts_with($command, 'composer show')) {
                return ['success' => true, 'output' => json_encode($this->show ?? ['versions' => ['11.2.1']]), 'exit_code' => 0];
            }

            if ($command === 'cat composer.json') {
                return ['success' => true, 'output' => json_encode($this->composerJson), 'exit_code' => 0];
            }

            if (str_starts_with($command, 'composer depends')) {
                return ['success' => true, 'output' => $this->dependsOutput, 'exit_code' => 0];
            }

            if (str_starts_with($command, 'composer why-not')) {
                return ['success' => false, 'output' => $this->whyNotOutput, 'exit_code' => 1];
            }

            if (str_starts_with($command, 'vendor/bin/drush config:status')) {
                return ['success' => true, 'output' => $this->configStatusOutput, 'exit_code' => 0];
            }

            return ['success' => true, 'output' => $command . ' passed.', 'exit_code' => 0];
        }

        public function updateComposerConstraints(Environment $env, array $packageVersions): array
        {
            $this->constraintUpdates[] = $packageVersions;

            return ['success' => true, 'output' => './composer.json has been updated', 'exit_code' => 0];
        }

        public function runGitCommand(Environment $env, array $args): array
        {
            $this->gitCommands[] = $args;
            if ($args === ['branch', '--show-current']) {
                return ['success' => true, 'output' => $env->branch, 'exit_code' => 0];
            }

            if (($args[0] ?? null) === 'status') {
                return ['success' => true, 'output' => $this->alreadyCommitted ? '' : " M composer.lock\n", 'exit_code' => 0];
            }

            if ($args === ['diff', '--cached', '--name-status']) {
                return ['success' => true, 'output' => "M\tcomposer.lock", 'exit_code' => 0];
            }

            if ($args === ['diff', '--cached', '--name-only']) {
                return ['success' => true, 'output' => 'config/sync/system.performance.yml', 'exit_code' => 0];
            }

            if (($args[0] ?? null) === 'rev-parse') {
                return ['success' => true, 'output' => 'updated-sha', 'exit_code' => 0];
            }

            if (($args[0] ?? null) === 'diff' && ($args[1] ?? null) === '--stat') {
                return ['success' => true, 'output' => ' composer.lock | 8 +++++---', 'exit_code' => 0];
            }

            if (($args[0] ?? null) === 'diff' && ($args[1] ?? null) === '--name-status') {
                return ['success' => true, 'output' => "M\tcomposer.lock", 'exit_code' => 0];
            }

            return ['success' => true, 'output' => 'git ' . implode(' ', $args), 'exit_code' => 0];
        }
    };
}

function pilotSecurityOwner(): array
{
    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');

    return [$user, Site::factory()->create(['user_id' => $user->id])];
}

function githubWebhookPayload(string $branch = 'feature-translations', string $repository = 'acme/settle-railway', string $sha = 'abc123'): array
{
    return [
        'ref' => "refs/heads/{$branch}",
        'after' => $sha,
        'repository' => ['full_name' => $repository],
        'head_commit' => ['message' => 'feat: update translations'],
    ];
}

function githubWebhookHeaders(array $payload, ?string $secret = 'test-github-secret'): array
{
    $body = json_encode($payload);

    return [
        'X-GitHub-Event' => 'push',
        'X-Hub-Signature-256' => 'sha256=' . hash_hmac('sha256', (string) $body, (string) $secret),
    ];
}
