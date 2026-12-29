<?php

namespace App\Services;

use App\Models\Backup;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\SecurityAudit;
use App\Models\SecurityFinding;
use App\Models\Site;
use App\Models\SiteDomain;
use App\Services\Demo\DemoMode;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;

/**
 * The "Site status" list on a site's overview: one line each for the site, its last production deployment,
 * backups, security updates, domains and monitoring. Items that need a person carry a note and a link to the right page.
 * A site whose Production has never deployed successfully is "Not live yet", and nothing claims an older version runs.
 */
class SiteStatusSummary
{
    public function __construct(private readonly RadarService $radar, private readonly EndOfLifeService $endOfLife, private readonly PilotSecurityStatus $securityStatus) {}

    /** @return list<array<string, mixed>> */
    public function for(Site $site): array
    {
        $production = $site->productionEnvironment;
        $latest = $production instanceof Environment
            ? Deployment::query()->where('site_id', $site->id)->where('environment_id', $production->id)->latest()->first()
            : null;
        $everDeployed = $production instanceof Environment
            && Deployment::query()->where('environment_id', $production->id)->where('status', 'success')->exists();
        $needsInstaller = $site->status === 'active' && $production instanceof Environment && $production->drupal_installed_at === null && ! $latest instanceof Deployment;
        $items = [$this->site($site, $production, $latest, $everDeployed, $needsInstaller)];

        if ($production instanceof Environment) {
            $items[] = $this->deployment($site, $latest, $everDeployed);
            $items[] = $this->backups($site, $production->id, route('sites.backups', [$site->slug, 'env' => $production->slug]), $everDeployed);
        }

        $items[] = $this->security($site, $everDeployed);

        // Serving the site's own pages: deployed, or set up some other way (a copy) with Drupal installed.
        $serving = $everDeployed || ($site->status === 'active' && ! $needsInstaller && ! $latest instanceof Deployment);
        $items[] = $this->domains($site, $serving);
        $items[] = $this->monitoring($site, $serving, $needsInstaller);

        return $items;
    }

    /** @return array<string, mixed> */
    private function site(Site $site, mixed $production, ?Deployment $latest, bool $everDeployed, bool $needsInstaller): array
    {
        $waiting = $site->deletionWaitingReason();
        if ($waiting !== null) {
            return ['name' => 'Site', 'icon' => 'lucide:globe', 'status' => 'warning', 'state' => 'Deletion waiting for a server', 'note' => $waiting];
        }

        if ($needsInstaller) {
            return ['name' => 'Site', 'icon' => 'lucide:globe', 'status' => 'warning', 'state' => 'Setup not finished', 'detail' => 'Visitors see the Drupal installer'];
        }

        // Deployments have started but none has succeeded, so whatever answers health checks is not the site yet.
        if ($site->status === 'active' && $production instanceof Environment && ! $everDeployed && ($latest instanceof Deployment || $production->last_health_check_at === null)) {
            return ['name' => 'Site', 'icon' => 'lucide:globe', 'status' => 'neutral', 'state' => 'Not live yet', 'detail' => 'No version has been deployed'];
        }

        if ($site->status === 'active' && $production instanceof Environment && $production->last_health_check_at !== null) {
            // Checks run every few minutes; an hour-old result says nothing about now. Demo data is simulated.
            $checkedAt = Carbon::parse($production->last_health_check_at);
            if ($checkedAt->lt(now()->subHour()) && ! DemoMode::enabled()) {
                return ['name' => 'Site', 'icon' => 'lucide:globe', 'status' => 'warning', 'state' => 'No recent check',
                    'detail' => 'Last checked ' . $checkedAt->diffForHumans(), 'href' => route('sites.radar', array_filter([$site->slug, 'env' => $this->productionSlug($site)]))];
            }

            return $production->health_ok
                ? ['name' => 'Site', 'icon' => 'lucide:globe', 'status' => 'success', 'state' => 'Working']
                : ['name' => 'Site', 'icon' => 'lucide:globe', 'status' => 'danger', 'state' => 'Not responding',
                    'note' => $production->health_message ?: 'The live site did not answer its last health check.', 'href' => route('sites.radar', array_filter([$site->slug, 'env' => $this->productionSlug($site)]))];
        }

        [$status, $state] = match ($site->status) {
            'active' => ['success', 'Active'],
            'provisioning' => ['running', 'Being created'],
            'failed' => ['danger', 'Setup failed'],
            'billing_required' => ['warning', 'Billing needed'],
            default => ['neutral', ucfirst(str_replace('_', ' ', (string) $site->status))],
        };

        return ['name' => 'Site', 'icon' => 'lucide:globe', 'status' => $status, 'state' => $state] + match ($site->status) {
            'failed' => ['note' => 'Setting up this site did not finish.'],
            'billing_required' => ['note' => 'Billing is needed to keep the custom domain live.', 'href' => route('sites.settings', $site->slug)],
            default => [],
        };
    }

    /** @return array<string, mixed> */
    private function deployment(Site $site, ?Deployment $deployment, bool $everDeployed): array
    {
        $item = ['name' => match (true) {
            $everDeployed && $deployment?->status === 'queued' => 'Next deployment',
            $everDeployed || ! $deployment instanceof Deployment => 'Last deployment',
            default => 'First deployment',
        }, 'icon' => 'lucide:rocket'];

        if (! $deployment instanceof Deployment) {
            return $item + ['status' => 'pending', 'state' => 'None yet'];
        }

        $moment = $deployment->finished_at ?? $deployment->started_at ?? $deployment->created_at;
        $when = $moment instanceof DateTimeInterface ? Carbon::instance($moment)->diffForHumans() : null;

        return $item + match ($deployment->status) {
            'success' => ['status' => 'success', 'state' => 'Succeeded', 'detail' => $when],
            'failed' => [
                'status' => 'danger', 'state' => 'Failed', 'detail' => $when,
                'note' => $everDeployed
                    ? 'The last deployment to Production failed. The previous version is still running.'
                    : 'The first deployment to Production failed, so nothing is live yet.',
                'href' => route('deployments.show', [$site->slug, $deployment->id]),
            ],
            'running' => ['status' => 'running', 'state' => 'Building now', 'detail' => $when],
            'pending' => ['status' => 'running', 'state' => 'Starting', 'detail' => $when],
            'queued' => [
                'status' => 'warning', 'state' => 'Waiting for release', 'detail' => $when,
                'note' => 'A change is waiting to be released to Production.',
                'href' => route('deployments.index', array_filter([$site->slug, 'env' => $this->productionSlug($site)])),
            ],
            default => ['status' => 'neutral', 'state' => ucfirst((string) $deployment->status), 'detail' => $when],
        };
    }

    /** @return array<string, mixed> */
    private function backups(Site $site, int $environmentId, string $href, bool $everDeployed): array
    {
        $latest = Backup::query()->where('site_id', $site->id)->where('environment_id', $environmentId)->whereIn('status', ['complete', 'failed'])->latest()->first();
        $item = ['name' => 'Backups', 'icon' => 'lucide:archive'];

        if (! $latest instanceof Backup) {
            return $item + ($everDeployed ? ['status' => 'pending', 'state' => 'None yet'] : ['status' => 'neutral', 'state' => 'After the first deploy']);
        }

        if ($latest->status === 'failed') {
            return $item + ['status' => 'danger', 'state' => 'Last backup failed', 'detail' => $latest->created_at?->diffForHumans(), 'note' => 'The most recent backup of Production failed.', 'href' => $href];
        }

        // Backups run nightly, so anything older than a day and a half means one was missed.
        if ($latest->created_at?->lt(now()->subHours(36))) {
            return $item + ['status' => 'warning', 'state' => 'Out of date', 'detail' => $latest->created_at->diffForHumans(), 'note' => 'Production has not been backed up since ' . $latest->created_at->diffForHumans() . '.', 'href' => $href];
        }

        return $item + ['status' => 'success', 'state' => 'Up to date', 'detail' => $latest->created_at?->diffForHumans()];
    }

    /** @return array<string, mixed> */
    private function security(Site $site, bool $everDeployed): array
    {
        $runs = $this->securityStatus->counts($site);
        $item = ['name' => 'Security', 'icon' => 'lucide:shield-check'];
        if (array_sum($runs) === 0) {
            // Green only when a scan actually ran and passed: no scan, a running one or a failed one is not "secure".
            $audit = $site->securityAudits()->whereNotNull('completed_at')->latest('completed_at')->first();

            return match (true) {
                ! $audit instanceof SecurityAudit => $item + ($everDeployed
                    ? ['status' => 'neutral', 'state' => 'Not scanned yet']
                    : ['status' => 'neutral', 'state' => 'After the first deploy']),
                $audit->status === 'failed' => $item + ['status' => 'warning', 'state' => 'Last scan failed',
                    'note' => 'The last security scan did not finish, so Lifna cannot say whether updates are needed.',
                    'href' => route('security-updates.index', $site->slug)],
                $site->securityFindings()->where('status', SecurityFinding::STATUS_AWAITING_DEPLOY)->exists() => $item + ['status' => 'warning', 'state' => 'Fixes waiting for a deploy',
                    'note' => 'Security fixes are on the default branch but not on production yet.',
                    'href' => route('security-updates.index', $site->slug)],
                ($ended = $this->endOfLife->endedDrupalMajor($site)) !== null => $item + ['status' => 'danger', 'state' => 'Drupal ' . $ended['major'] . ' is end of life',
                    'note' => 'Drupal ' . $ended['major'] . ' no longer gets security fixes.',
                    'href' => route('docs.guides.show', 'upgrade-drupal')],
                default => $item + ['status' => 'success', 'state' => 'No updates waiting',
                    'detail' => $audit->completed_at ? 'Scanned ' . Carbon::parse($audit->completed_at)->diffForHumans() : null],
            };
        }

        $href = route('security-updates.index', $site->slug);
        $updates = fn (int $count): string => $count . ' ' . str('update')->plural($count);

        return $item + match (true) {
            $runs['blocked'] > 0 => ['status' => 'warning', 'state' => $updates($runs['blocked']) . ' blocked', 'href' => $href,
                'detail' => $runs['ready'] > 0 ? $runs['ready'] . ' more ready for review' : null,
                'note' => 'Lifna stopped ' . ($runs['blocked'] === 1 ? 'a security update' : $runs['blocked'] . ' security updates') . ' and needs someone to look at ' . ($runs['blocked'] === 1 ? 'it.' : 'them.')],
            $runs['ready'] > 0 => ['status' => 'warning', 'state' => $updates($runs['ready']) . ' to review', 'href' => $href,
                'note' => $runs['ready'] . ' security ' . str('update')->plural($runs['ready']) . ' ' . ($runs['ready'] === 1 ? 'is' : 'are') . ' ready for review.'],
            default => ['status' => 'running', 'state' => $updates($runs['working']) . ' being prepared', 'href' => $href],
        };
    }

    /** Only people who can edit the site can open its Domains page. */
    private function domainsUrl(Site $site): ?string
    {
        return Gate::allows('update', $site) ? route('sites.domains', $site->slug) : null;
    }

    /** @return array<string, mixed> */
    private function domains(Site $site, bool $serving = true): array
    {
        $domains = $site->domains()->get();
        if ($domains->isEmpty()) {
            return ['name' => 'Domains', 'icon' => 'lucide:link', 'status' => 'neutral', 'state' => 'Lifna address only', 'detail' => $site->slug . '.' . $site->siteDomain(), 'href' => $this->domainsUrl($site)];
        }

        $verified = $domains->where('verified', true)->count();
        $item = ['name' => 'Domains', 'icon' => 'lucide:link', 'state' => $verified . ' of ' . $domains->count() . ' connected'];

        // A domain pointing at Lifna is not the same as the site answering on it.
        if ($verified === $domains->count()) {
            return $item + ($serving ? ['status' => 'success'] : ['status' => 'neutral', 'detail' => 'Site not live yet']);
        }

        $waiting = $domains->firstWhere('verified', false);

        return $item + ['status' => 'warning', 'note' => ($waiting instanceof SiteDomain ? $waiting->domain : 'A domain') . ' is waiting for its DNS record.', 'href' => $this->domainsUrl($site)];
    }

    /**
     * Monitoring, so the list reads as one fact per area and fills its rows. It is "Off" when the installation
     * tracks neither errors nor performance, and waits for the first successful deploy otherwise.
     *
     * @return array<string, mixed>
     */
    private function monitoring(Site $site, bool $live, bool $needsInstaller = false): array
    {
        $item = ['name' => 'Monitoring', 'icon' => 'lucide:activity'];

        if (! $this->radar->enabled()) {
            return $item + ['status' => 'neutral', 'state' => 'Off', 'detail' => 'Not turned on for this installation'];
        }

        if (! $live) {
            return $item + ['status' => 'neutral', 'state' => $needsInstaller ? 'After setup' : 'After the first deploy'];
        }

        $issues = $this->radar->activeIssueCount($site, $site->productionEnvironment instanceof Environment ? $site->productionEnvironment : null);

        return $item + ($issues === 0
            ? ['status' => 'success', 'state' => 'No open errors', 'href' => route('sites.radar', array_filter([$site->slug, 'env' => $this->productionSlug($site)]))]
            : ['status' => 'warning', 'state' => $issues . ' open ' . str('error')->plural($issues), 'href' => route('sites.radar', array_filter([$site->slug, 'env' => $this->productionSlug($site)])),
                'note' => $issues . ' ' . str('error')->plural($issues) . ' seen on Production in the last day ' . ($issues === 1 ? 'is' : 'are') . ' still open.']);
    }

    private function productionSlug(Site $site): ?string
    {
        return $site->productionEnvironment instanceof Environment ? $site->productionEnvironment->slug : null;
    }
}
