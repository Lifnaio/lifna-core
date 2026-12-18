<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Environment;
use App\Models\PilotEvent;
use App\Models\SecurityAudit;
use App\Models\Site;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

class DependencyCheckService
{
    public function __construct(
        private readonly SiteProvisioningService $provisioner,
        private readonly JavaScriptAuditService $javascript,
        private readonly PilotSecurityService $pilot,
    ) {}

    /**
     * Runs alongside the Composer audit: audits production's JavaScript lockfiles onto the
     * audit record, and reads every live environment's runtime versions for end-of-life tracking.
     */
    public function run(Site $site, SecurityAudit $audit): void
    {
        $environments = $site->auditableEnvironments()->get();
        $production = $environments->firstWhere('type', 'production');

        foreach ($environments as $environment) {
            try {
                $inventory = $this->inventory($environment);
            } catch (\Throwable $exception) {
                Log::warning('Dependency inventory failed', ['environment_id' => $environment->id, 'error' => $exception->getMessage()]);
                if ($environment->is($production)) {
                    $this->recordJavaScriptFailure($site, $audit, $exception->getMessage());
                }

                continue;
            }

            $environment->update([
                'runtime_versions' => array_intersect_key($inventory, array_flip(['php', 'drupal', 'node', 'database'])),
                'runtime_versions_checked_at' => now(),
            ]);

            if ($environment->is($production)) {
                $this->recordJavaScriptAudit($site, $audit, $inventory['lockfiles']);
            }
        }
    }

    /**
     * @return array{php: string|null, drupal: string|null, node: string|null, database: string|null, lockfiles: array<string, string>}
     */
    public function inventory(Environment $environment): array
    {
        $result = $this->provisioner->collectDependencyInventory($environment);
        $data = json_decode($result['output'], true);
        if (! $result['success'] || ! is_array($data)) {
            throw new RuntimeException('Could not read installed versions (exit ' . $result['exit_code'] . '): ' . Str::limit(trim($result['error_output'] . "\n" . $result['output']), 1000));
        }

        $gzipped = is_string($data['lockfiles'] ?? null) ? base64_decode($data['lockfiles'], true) : false;
        $json = is_string($gzipped) ? @gzdecode($gzipped) : false;
        $lockfiles = is_string($json) ? json_decode($json, true) : null;
        if (! is_array($lockfiles)) {
            throw new RuntimeException('The environment returned unreadable lockfiles.');
        }

        $string = fn (mixed $value): ?string => is_string($value) && $value !== '' ? Str::limit($value, 100, '') : null;

        return [
            'php' => $string($data['php'] ?? null),
            'drupal' => $string($data['drupal'] ?? null),
            'node' => $string($data['node'] ?? null),
            'database' => $string($data['database'] ?? null),
            'lockfiles' => array_filter($lockfiles, fn (mixed $contents, mixed $path): bool => is_string($contents) && is_string($path), ARRAY_FILTER_USE_BOTH),
        ];
    }

    /** @param array<string, string> $lockfiles */
    private function recordJavaScriptAudit(Site $site, SecurityAudit $audit, array $lockfiles): void
    {
        try {
            $result = $this->javascript->audit($lockfiles);
        } catch (\Throwable $exception) {
            $this->recordJavaScriptFailure($site, $audit, $exception->getMessage());

            return;
        }

        $audit->update(['javascript_result' => [...$result, 'checked_at' => now()->toIso8601String()], 'javascript_failure' => null]);

        $count = count($result['advisories']);
        $files = count($result['lockfiles']);
        $message = match (true) {
            $files === 0 => 'JavaScript audit completed: no package-lock.json or yarn.lock found.',
            $count === 0 => 'JavaScript audit completed: no known vulnerabilities in ' . $files . ' ' . Str::plural('lockfile', $files) . '.',
            default => 'JavaScript audit completed: ' . $count . ' ' . Str::plural('advisory', $count) . ' in ' . $files . ' ' . Str::plural('lockfile', $files) . '.',
        };
        PilotEvent::create([
            'site_id' => $site->id,
            'type' => 'javascript_audit_completed',
            'status' => $count === 0 ? 'secure' : 'findings_detected',
            'message' => $message,
            'metadata' => ['advisories' => $count, 'lockfiles' => $result['lockfiles']],
        ]);

        if ($count > 0 && $site->pilot_security_updates_enabled) {
            $this->pilot->recordJavaScriptFindings($site, $audit, $result['advisories']);
        }
    }

    private function recordJavaScriptFailure(Site $site, SecurityAudit $audit, string $reason): void
    {
        $audit->update(['javascript_failure' => Str::limit($reason, 2000)]);
        PilotEvent::create([
            'site_id' => $site->id,
            'type' => 'javascript_audit_failed',
            'status' => 'failed',
            'message' => 'JavaScript audit failed.',
            'metadata' => ['reason' => $reason],
        ]);
    }
}
