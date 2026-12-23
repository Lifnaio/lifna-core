<?php

namespace App\Services;

use App\Jobs\CreateEnvironmentJob;
use App\Models\Agency;
use App\Models\ClientTask;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ClientTaskService
{
    public function __construct(
        private readonly ActionRecorder $recorder,
        private readonly DeploymentService $deploymentService,
        private readonly SiteProvisioningService $provisioner,
    ) {}

    /**
     * @param  array{title: string, prompt: string, generated_tasks?: string|null, client_can_approve?: bool|int|string|null}  $data
     */
    public function createFromPrompt(?Agency $agency, User $user, Site $site, array $data): ClientTask
    {
        if ($agency && ! $site->agency()->is($agency)) {
            throw new \InvalidArgumentException('The selected site does not belong to this agency.');
        }

        if (! $site->canAddTestEnvironment()) {
            $limit = config('lifna.max_preview_environments');
            $limit = is_numeric($limit) ? (int) $limit : 0;

            throw new \RuntimeException('Maximum preview environments reached (' . $limit . ').');
        }

        /** @var ClientTask $task */
        $task = DB::transaction(function () use ($agency, $data, $site, $user): ClientTask {
            /** @var ClientTask $task */
            $task = ClientTask::create([
                'agency_id' => $agency?->id,
                'site_id' => $site->id,
                'created_by' => $user->id,
                'title' => $data['title'],
                'prompt' => $data['prompt'],
                'generated_tasks' => $data['generated_tasks'] ?? null,
                'client_can_approve' => (bool) ($data['client_can_approve'] ?? false),
                'status' => 'current',
            ]);

            $env = $this->createDraftEnvironment($task, $site);
            $task->update(['environment_id' => $env->id]);

            $site->increment('preview_env_count');

            return $task;
        });

        return $task->refresh();
    }

    public function spinUpDraftEnvironment(ClientTask $task, User $user): Environment
    {
        /** @var Environment|null $env */
        $env = $task->environment()->first();
        if (! $env) {
            throw new \RuntimeException('This task does not have a draft environment.');
        }

        if ($env->status !== 'draft') {
            return $env;
        }

        /** @var Site|null $site */
        $site = $task->site()->first();
        $action = $this->recorder->start('provision', $site, $env, $user, "Provisioning {$env->name} task environment");
        $action->update(['status' => 'pending', 'message' => 'Provisioning queued...']);

        $env->update(['status' => 'provisioning']);

        CreateEnvironmentJob::dispatch($env, $action->id, autoSyncFromProduction: true)
            ->onQueue('provisioning');

        return $env->refresh();
    }

    public function approveAndMerge(ClientTask $task, User $user): void
    {
        if ($task->isArchived()) {
            throw new \RuntimeException('Archived tasks cannot be approved.');
        }

        if ($task->isApproved()) {
            return;
        }

        /** @var Site|null $site */
        $site = $task->site()->first();
        /** @var Environment|null $env */
        $env = $task->environment()->first();
        if (! $site || ! $env) {
            throw new \RuntimeException('This task is missing its site or draft environment.');
        }

        $action = $this->recorder->start('promote', $site, $env, $user, "Merge {$env->branch} for {$task->title}");

        $merged = $this->provisioner->mergeBranch($site, $env->branch, $site->git_default_branch);
        if (! $merged) {
            $action->fail('Merge failed.');

            throw new \RuntimeException('Merge failed.');
        }

        /** @var Environment|null $prodEnv */
        $prodEnv = $site->productionEnvironment()->first();
        if ($prodEnv) {
            $this->deploymentService->deploy($site, $prodEnv, $site->git_default_branch, $user, 'client_task');
        }

        $task->update([
            'status' => 'approved',
            'approved_by' => $user->id,
            'approved_at' => now(),
        ]);

        $action->succeed('Task approved and merged.');
    }

    public function archive(ClientTask $task): void
    {
        $task->update([
            'status' => 'archived',
            'archived_at' => now(),
        ]);
    }

    private function createDraftEnvironment(ClientTask $task, Site $site): Environment
    {
        $branch = $this->branchNameFor($task);
        $slug = $this->slugForBranch($branch);
        /** @var Environment|null $sourceEnv */
        $sourceEnv = $site->productionEnvironment()->first();

        /** @var Environment $env */
        $env = $site->environments()->create([
            'name' => $task->title,
            'slug' => $slug,
            'type' => 'preview',
            'inherit_build_commands' => true,
            'inherit_deploy_commands' => true,
            'branch' => $branch,
            'url' => $site->getPreviewUrl($branch),
            'status' => 'draft',
            'php_version' => $site->php_version ?: config('lifna.default_php_version'),
            'source_environment_id' => $sourceEnv?->id,
        ]);

        return $env;
    }

    private function branchNameFor(ClientTask $task): string
    {
        $slug = Str::slug($task->title) ?: 'task';

        return 'client-task/' . (int) $task->id . '-' . Str::limit($slug, 40, '');
    }

    private function slugForBranch(string $branch): string
    {
        return substr((string) preg_replace('/[^a-z0-9\-]/', '-', strtolower($branch)), 0, 63);
    }
}
