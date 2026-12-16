<?php

namespace App\Jobs;

use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use App\Services\ActionRecorder;
use App\Services\EnvironmentService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class RemovePilotPreviewJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // A deploy or provision in flight can take a while; keep waiting for it to finish.
    public int $tries = 30;

    public int $maxExceptions = 3;

    public int $timeout = 600;

    public function __construct(public readonly int $environmentId, public readonly ?int $userId = null) {}

    public function handle(EnvironmentService $environments, ActionRecorder $recorder): void
    {
        $env = Environment::with('site')->find($this->environmentId);
        if (! $env instanceof Environment || ! $env->isPreview() || $env->status === 'deleting') {
            return;
        }
        if (in_array($env->status, ['provisioning', 'deploying', 'pausing'], true)) {
            $this->release(120);

            return;
        }

        $site = $env->site instanceof Site ? $env->site : null;
        $action = $recorder->start('environment_delete', $site, $env, User::find($this->userId), "Deleting preview {$env->name}: Lifna Pilot no longer needs it");

        try {
            $environments->deleteEnvironment($env);
        } catch (\Throwable $e) {
            $action->fail('Could not delete the preview: ' . $e->getMessage());

            throw $e;
        }

        $action->succeed("Preview {$env->name} deleted at Lifna Pilot's request.");
    }
}
