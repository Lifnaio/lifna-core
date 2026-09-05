<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Environment;
use App\Models\Site;
use App\Services\PilotSecurityService;
use App\Services\SiteProvisioningService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SecurityUpdateCheckJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 600;

    public function __construct(private readonly Site $site) {}

    public int $uniqueFor = 3600;

    public function uniqueId(): string
    {
        return "pilot-security-audit:{$this->site->id}";
    }

    public function handle(PilotSecurityService $service, SiteProvisioningService $provisioner): void
    {
        $site = $this->site->fresh();
        if (! $site?->pilot_security_updates_enabled) {
            return;
        }

        $environment = $site->productionEnvironment;
        if (! $environment instanceof Environment) {
            $service->recordFailure($site, null, 'No production environment is available to audit.');

            return;
        }

        $commit = $provisioner->runGitCommand($environment, ['rev-parse', 'HEAD']);
        $commitSha = $commit['success'] ? trim((string) $commit['output']) : null;
        $result = $provisioner->runBuildCommand($environment, 'composer audit --format=json --no-interaction');
        $output = (string) ($result['output'] ?? '');

        // Composer returns 1 when advisories are found; valid JSON still represents a successful audit.
        if (json_decode($output, true) === null) {
            $service->recordFailure($site, $commitSha, 'Composer audit failed: ' . substr($output, 0, 2000));

            return;
        }

        $service->recordAudit($site, $commitSha, $output);
    }
}
