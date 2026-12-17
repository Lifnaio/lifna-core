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

        foreach (EnvironmentCommandService::lines($site->buildStepsFor($env->type)) as $line) {
            $appendLog('Running site-wide build step: ' . $line);
            $progress?->__invoke("build: {$line}");

            $result = $this->provisioner->runBuildCommand($env, $line);
            $steps[] = ['step' => "build:{$line}", 'status' => $result['success'] ? 'ok' : 'failed', 'output' => $result['output']];

            if (trim((string) $result['output']) !== '') {
                $appendLog((string) $result['output']);
            }

            if (! $result['success']) {
                return [
                    'success' => false,
                    'reason' => 'site-wide build step failed: ' . mb_strimwidth($line, 0, 120, '…'),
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
