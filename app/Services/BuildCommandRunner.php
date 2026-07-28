<?php

namespace App\Services;

use App\Models\Environment;
use App\Models\Site;
use Closure;

class BuildCommandRunner
{
    public function __construct(
        private readonly SiteProvisioningService $provisioner,
    ) {}

    /**
     * @return array{success: bool, reason: ?string, steps: array<int, array{step: string, status: string, output: mixed}>}
     */
    public function runForEnvironment(Environment $env, Closure $appendLog, ?Closure $progress = null): array
    {
        $steps = [];
        $site = $env->site;
        if (! $site instanceof Site) {
            return [
                'success' => false,
                'reason' => 'Environment has no site.',
                'steps' => [],
            ];
        }

        /** @var \Illuminate\Database\Eloquent\Collection<int, \App\Models\BuildCommand> $buildCommands */
        $buildCommands = $site->buildCommands()->where('enabled', true)->get();

        foreach ($buildCommands as $cmd) {
            if (! $cmd->appliesToEnvironment($env->type)) {
                continue;
            }

            $appendLog("Running build command: {$cmd->name}");
            $progress?->__invoke("build: {$cmd->name}");

            $result = $this->provisioner->runBuildCommand($env, $cmd->command);
            $steps[] = ['step' => "build:{$cmd->name}", 'status' => $result['success'] ? 'ok' : 'failed', 'output' => $result['output']];

            if (trim((string) $result['output']) !== '') {
                $appendLog((string) $result['output']);
            }

            if (! $result['success']) {
                return [
                    'success' => false,
                    'reason' => "build command failed: {$cmd->name}",
                    'steps' => $steps,
                ];
            }
        }

        return [
            'success' => true,
            'reason' => null,
            'steps' => $steps,
        ];
    }
}
