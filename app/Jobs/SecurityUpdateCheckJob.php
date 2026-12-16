<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Exceptions\ServerExecutionUnavailableException;
use App\Models\Environment;
use App\Models\Site;
use App\Services\GitHubService;
use App\Services\PilotLockAuditor;
use App\Services\PilotSecurityService;
use App\Services\SiteProvisioningService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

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

        try {
            $commit = $provisioner->runGitCommand($environment, ['rev-parse', 'HEAD']);
            $commitSha = $commit['success'] ? trim((string) $commit['output']) : null;
            $result = $provisioner->runComposerAudit($environment);
        } catch (ServerExecutionUnavailableException $e) {
            // Otherwise the job dies and the Security page shows "Audit running" forever.
            $service->recordFailure($site, null, $e->getMessage());

            return;
        }
        $report = json_decode($result['output'], true);

        if (! $result['success'] || ! is_array($report) || ! array_key_exists('advisories', $report)) {
            $detail = trim($result['error_output'] . "\n" . $result['output']);
            $service->recordFailure($site, $commitSha, 'Composer audit failed (exit ' . $result['exit_code'] . '): ' . substr($detail, 0, 2000));

            return;
        }

        $defaultBranchAdvisories = filled($report['advisories']) ? $this->defaultBranchAdvisories($site) : null;

        $service->recordAudit($site, $commitSha, $report, $defaultBranchAdvisories);
    }

    /**
     * Production can lag the default branch on manual-deploy sites, so an advisory
     * already fixed (or merged by Pilot) there must not start another update run.
     *
     * @return list<array{package: string, advisory_id: string, cve: string|null}>|null
     */
    private function defaultBranchAdvisories(Site $site): ?array
    {
        if ($site->git_provider !== 'github') {
            return null;
        }

        try {
            $github = app(GitHubService::class);
            $lock = $github->composerLockAtCommit($site, $github->defaultBranchCommit($site));

            return app(PilotLockAuditor::class)->audit($lock);
        } catch (\Throwable $exception) {
            Log::warning('Pilot could not audit the default branch; using the production audit alone', [
                'site_id' => $site->id,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }
}
