<?php

namespace App\Console\Commands;

use App\Jobs\SecurityUpdateCheckJob;
use App\Models\SecurityAudit;
use App\Models\Site;
use Illuminate\Console\Command;

class SecurityUpdateCheckCommand extends Command
{
    protected $signature = 'lifna:security-updates {--site=} {--failed-only : Only sites whose latest audit in the last day failed, so a Pod that was offline at night is audited again the same day}';

    protected $description = 'Check for Drupal security updates on eligible sites';

    public function handle(): int
    {
        $query = Site::where('status', 'active')
            ->where('pilot_security_updates_enabled', true)
            ->whereIn('billing_status', ['active', 'exempt', 'server']);

        if ($siteSlug = $this->option('site')) {
            $query->where('slug', $siteSlug);
        }

        $sites = $query->get();
        $count = 0;
        $failedOnly = (bool) $this->option('failed-only');

        foreach ($sites as $site) {
            if ($failedOnly && ! $this->latestAuditFailedRecently($site)) {
                continue;
            }
            SecurityUpdateCheckJob::dispatch($site)->onQueue('security-updates');
            $count++;
            $this->line("Queued security update check for: {$site->slug}");
        }

        $this->info("Queued {$count} security update check(s).");

        return self::SUCCESS;
    }

    private function latestAuditFailedRecently(Site $site): bool
    {
        $latest = SecurityAudit::query()->where('site_id', $site->id)->latest('id')->first();

        return $latest instanceof SecurityAudit
            && $latest->status === 'failed'
            && $latest->created_at !== null
            && $latest->created_at->greaterThan(now()->subDay());
    }
}
