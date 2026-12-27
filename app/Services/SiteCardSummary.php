<?php

namespace App\Services;

use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Site;
use App\Models\UsageRecord;
use DateTimeInterface;
use Illuminate\Support\Carbon;

/**
 * What a site card shows on the sites list. Health, the last deployment and what is waiting for a person are
 * separate facts: none is worked out from another, so a healthy site can still have something to review.
 */
class SiteCardSummary
{
    public function __construct(private readonly EndOfLifeService $endOfLife) {}

    /** @return array<string, mixed> */
    public function for(Site $site): array
    {
        $production = $site->relationLoaded('environments')
            ? $site->environments->firstWhere('type', 'production')
            : $site->productionEnvironment;
        $deployment = $production instanceof Environment
            ? Deployment::query()->where('site_id', $site->id)->where('environment_id', $production->id)->latest()->first()
            : null;
        $everDeployed = $production instanceof Environment
            && Deployment::query()->where('environment_id', $production->id)->where('status', 'success')->exists();
        $needsInstaller = $site->status === 'active' && $production instanceof Environment && $production->drupal_installed_at === null && $deployment === null;
        $queued = (int) ($site->queued_deployments_count ?? $site->queuedDeployments()->count());
        $security = (int) ($site->open_pilot_tasks_count ?? $site->openPilotTasks()->count());

        return [
            'host' => $site->primaryDomain->domain ?? ($site->custom_domain ?: $site->slug . '.' . $site->siteDomain()),
            'initials' => $this->initials($site->name),
            'hosting' => $site->isDedicated() || $site->runsOnOwnServer() ? 'Your server' : 'Lifna’s server',
            'plan' => $this->plan($site),
            'health' => $this->health($site, $production, $everDeployed, $needsInstaller),
            'deploy' => $this->deploy($deployment, $everDeployed),
            'needs' => $this->needs($site, $production, $deployment, $everDeployed, $needsInstaller, $queued, $security),
            'server' => $this->server($site),
        ];
    }

    private function initials(string $name): string
    {
        return strtoupper(collect(preg_split('/[\s\-_]+/', trim($name)) ?: [])->filter()->take(2)->map(fn (string $word): string => mb_substr($word, 0, 1))->join(''));
    }

    private function plan(Site $site): string
    {
        return match ($site->billing_status) {
            'active' => 'Live plan, billed per site',
            'exempt', 'server' => 'No per-site charge',
            'past_due' => 'Payment failed',
            'restricted' => 'Restricted',
            'suspended' => 'Suspended',
            'cancelled' => 'Cancelled',
            'billing_required' => 'Billing required',
            default => $site->isInTrialPeriod() ? $this->trial($site) : 'Free',
        };
    }

    private function trial(Site $site): string
    {
        $ends = $site->trial_ends_at ?? $site->created_at?->copy()->addDays(config()->integer('lifna.free_trial_days'));
        $days = $ends ? (int) ceil(now()->diffInHours($ends, false) / 24) : 0;

        return $days > 0 ? 'Per-site trial, ' . $days . ' ' . str('day')->plural($days) . ' left' : 'Per-site trial';
    }

    /** @return array{tone: string, label: string} */
    private function health(Site $site, mixed $production, bool $everDeployed, bool $needsInstaller): array
    {
        if ($site->deletionWaitingReason() !== null) {
            return ['tone' => 'warning', 'label' => 'Deletion waiting for a server'];
        }
        if ($needsInstaller) {
            return ['tone' => 'warning', 'label' => 'Setup not finished'];
        }
        if ($site->status === 'active' && $production instanceof Environment && ! $everDeployed && $production->last_health_check_at === null) {
            return ['tone' => 'neutral', 'label' => 'Not live yet'];
        }

        // A live site's word comes from its last health check, so "Working" means it answered, not just that it exists.
        if ($site->status === 'active' && $production instanceof Environment && $production->last_health_check_at !== null) {
            return $production->health_ok ? ['tone' => 'success', 'label' => 'Working'] : ['tone' => 'danger', 'label' => 'Not responding'];
        }

        return match ($site->status) {
            'active' => ['tone' => 'success', 'label' => 'Active'],
            'provisioning' => ['tone' => 'running', 'label' => 'Being created'],
            'failed' => ['tone' => 'danger', 'label' => 'Setup failed'],
            'billing_required' => ['tone' => 'warning', 'label' => 'Billing needed'],
            default => ['tone' => 'neutral', 'label' => ucfirst(str_replace('_', ' ', (string) $site->status))],
        };
    }

    /** @return array{tone: string, icon: string, label: string, when: ?string} */
    private function deploy(?Deployment $deployment, bool $everDeployed = true): array
    {
        if (! $deployment instanceof Deployment) {
            return ['tone' => 'neutral', 'icon' => 'lucide:circle-dashed', 'label' => 'No deployments yet', 'when' => null];
        }

        $when = $this->ago($deployment->finished_at ?? $deployment->started_at ?? $deployment->created_at);

        return match ($deployment->status) {
            'running' => ['tone' => 'running', 'icon' => 'lucide:loader', 'label' => 'Building now', 'when' => $deployment->started_at ? 'started ' . $this->ago($deployment->started_at) : null],
            'failed' => ['tone' => 'danger', 'icon' => 'lucide:circle-x', 'label' => $everDeployed ? 'Deployment failed' : 'First deployment failed', 'when' => $when],
            'success' => ['tone' => 'success', 'icon' => 'lucide:circle-check', 'label' => 'Deployed', 'when' => $when],
            'queued' => ['tone' => 'neutral', 'icon' => 'lucide:clock', 'label' => 'Waiting for release', 'when' => $when],
            'pending' => ['tone' => 'running', 'icon' => 'lucide:clock', 'label' => 'Starting', 'when' => $when],
            default => ['tone' => 'neutral', 'icon' => 'lucide:circle-dashed', 'label' => ucfirst((string) $deployment->status), 'when' => $when],
        };
    }

    private function ago(mixed $moment): ?string
    {
        return $moment instanceof DateTimeInterface ? Carbon::instance($moment)->diffForHumans() : null;
    }

    /** @return list<array{key: string, icon: string, text: string, action: string, href: string}> */
    private function needs(Site $site, mixed $production, ?Deployment $deployment, bool $everDeployed, bool $needsInstaller, int $queued, int $security): array
    {
        $needs = [];

        if ($site->status === 'failed') {
            $needs[] = ['key' => 'setup-failed', 'icon' => 'lucide:circle-x', 'text' => 'Setting up this site did not finish.', 'action' => 'See what failed', 'href' => route('sites.show', $site->slug)];
        } elseif ($deployment?->status === 'failed') {
            $needs[] = $everDeployed
                ? ['key' => 'deploy-failed', 'icon' => 'lucide:circle-x', 'text' => 'The last deployment to Production failed. The previous version is still live.', 'action' => 'View log', 'href' => route('deployments.show', [$site->slug, $deployment->id])]
                : ['key' => 'deploy-failed', 'icon' => 'lucide:circle-x', 'text' => 'The first deployment did not finish, so the site is not live yet.', 'action' => 'See what failed', 'href' => route('deployments.show', [$site->slug, $deployment->id])];
        }

        if ($needsInstaller && $production instanceof Environment) {
            $needs[] = ['key' => 'installer', 'icon' => 'lucide:wrench', 'text' => 'The Drupal installer has not been completed, so visitors see the setup page.', 'action' => 'Open installer', 'href' => route('environments.open', [$site->slug, $production->slug])];
        }

        if ($security > 0) {
            $needs[] = ['key' => 'security-updates', 'icon' => 'lucide:shield-alert', 'text' => $security . ' security ' . str('update')->plural($security) . ' to review.', 'action' => 'Review', 'href' => route('security-updates.index', $site->slug)];
        }

        $ended = $this->endOfLife->endedDrupalMajor($site);
        if ($ended !== null) {
            $needs[] = ['key' => 'drupal-end-of-life', 'icon' => 'lucide:shield-x', 'text' => "Drupal {$ended['major']} reached end of life and gets no more security fixes." . ($ended['target'] !== null ? " Upgrade to Drupal {$ended['target']}." : ''), 'action' => 'How to upgrade', 'href' => route('support.help.show', 'upgrade-drupal')];
        }

        if ($queued > 0) {
            $needs[] = ['key' => 'deploy-ready', 'icon' => 'lucide:rocket', 'text' => $queued . ' ' . ($queued === 1 ? 'change is' : 'changes are') . ' waiting to be released.', 'action' => 'Review release', 'href' => route('deployments.index', $site->slug)];
        }

        $usage = $site->currentUsage;
        if ($usage instanceof UsageRecord && $usage->over_limit) {
            $needs[] = ['key' => 'over-limit', 'icon' => 'lucide:triangle-alert', 'text' => 'This site is over its usage limit.', 'action' => 'See usage', 'href' => route('sites.usage', $site->slug)];
        }

        if ($site->status === 'billing_required') {
            $needs[] = ['key' => 'billing', 'icon' => 'lucide:credit-card', 'text' => 'Billing is needed to keep the custom domain live.', 'action' => 'Set up billing', 'href' => route('sites.settings', $site->slug)];
        }

        return $needs;
    }

    /**
     * Figures the server reports for the whole machine, so the card labels them as the server's, not the site's.
     *
     * @return array{name: string, meters: array<string, int>}|null
     */
    public function server(Site $site): ?array
    {
        if (! $site->isDedicated() || ! $site->server) {
            return null;
        }

        $meters = array_filter([
            'Memory' => $site->server->usagePercent('memory'),
            'Disk' => $site->server->usagePercent('disk'),
        ], fn (?int $percent): bool => $percent !== null);

        return $meters === [] ? null : ['name' => $site->server->name, 'meters' => $meters];
    }
}
