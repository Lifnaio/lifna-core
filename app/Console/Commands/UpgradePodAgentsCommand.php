<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\PodAgentUpgradeService;
use Illuminate\Console\Command;

class UpgradePodAgentsCommand extends Command
{
    protected $signature = 'lifna:upgrade-pod-agents
        {--server= : Only this Pod (slug); runs even with LIFNA_POD_AUTO_UPGRADE off}
        {--force : Try again after a rollback or repeated failures}';

    protected $description = 'Send Pods on an older agent a signed job to upgrade to LIFNA_POD_AGENT_VERSION';

    public function handle(PodAgentUpgradeService $upgrades): int
    {
        $only = $this->option('server');
        $only = is_string($only) && $only !== '' ? $only : null;
        if ($only === null && ! config('lifna.pod.auto_upgrade')) {
            $this->info('LIFNA_POD_AUTO_UPGRADE is off; nothing sent.');

            return self::SUCCESS;
        }

        $warning = $upgrades->pinWarning();
        if ($warning !== null) {
            $this->warn($warning);
        }

        $result = $upgrades->dispatchDue((bool) $this->option('force'), $only);
        foreach ($result['dispatched'] as $slug) {
            $this->info("{$slug}: upgrade to {$result['target']} queued.");
        }
        foreach ($result['skipped'] as $slug => $reason) {
            $this->line("{$slug}: {$reason}");
        }
        if ($result['dispatched'] === [] && $result['skipped'] === []) {
            $this->info('Every Pod is on ' . ($result['target'] ?? 'the configured release') . '.');
        }

        return self::SUCCESS;
    }
}
