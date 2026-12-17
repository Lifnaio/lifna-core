<?php

namespace App\Services;

use App\Enums\PilotTaskState;
use App\Models\Environment;
use App\Models\PilotTask;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

class LegacyPilotCleanupService
{
    public function __construct(private readonly PilotEnvironmentService $environments, private readonly GitHubService $github, private readonly ActionRecorder $recorder) {}

    public function deactivate(PilotTask $task): void
    {
        $lock = Cache::lock('pilot-preparation:' . $task->id, 1860);
        if (! $lock->get()) {
            throw new RuntimeException('Security update run is still preparing; retry cleanup after it finishes.');
        }
        try {
            $task->refresh();
            if ($task->type !== 'security_update' || $task->security_audit_id !== null || $task->events()->where('type', 'legacy_deactivated')->exists()) {
                return;
            }
            $environment = $task->environment;
            $action = $this->recorder->start('restart', $task->site, $environment, null, 'Deactivate legacy security update preview');
            try {
                if (! in_array($task->state, [PilotTaskState::Cancelled, PilotTaskState::Resolved, PilotTaskState::Superseded], true)) {
                    $task->transitionTo(PilotTaskState::Cancelled, 'Replaced by grouped security updates with inactive previews.');
                }
                if ($environment instanceof Environment) {
                    if ($environment->type !== 'update' || $environment->site_id !== $task->site_id || $environment->branch !== $task->branch) {
                        throw new RuntimeException('Legacy environment does not match the security update run; manual review required.');
                    }
                    $environment->update(['deploy_mode' => 'manual']);
                    $this->environments->pause($environment);
                }
                $this->github->closeSecurityPullRequest($task);
                $task->events()->create([
                    'site_id' => $task->site_id,
                    'type' => 'legacy_deactivated',
                    'status' => 'complete',
                    'message' => 'Legacy security preview deactivated and unmerged PR closed. Branch and data retained.',
                ]);
                $action->succeed('Legacy security update preview deactivated.');
            } catch (\Throwable $exception) {
                $action->fail($exception->getMessage());
                throw $exception;
            }
        } finally {
            $lock->release();
        }
    }
}
