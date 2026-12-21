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
    /** @return array<string, mixed> */
    public function for(Site $site): array
    {
        $production = $site->relationLoaded('environments')
            ? $site->environments->firstWhere('type', 'production')
            : $site->productionEnvironment;
        $deployment = $production instanceof Environment
            ? Deployment::query()->where('site_id', $site->id)->where('environment_id', $production->id)->latest()->first()
            : null;
        $queued = (int) ($site->queued_deployments_count ?? $site->queuedDeployments()->count());
        $security = (int) ($site->open_pilot_tasks_count ?? $site->openPilotTasks()->count());

        return [
            'host' => $site->primaryDomain->domain ?? ($site->custom_domain ?: $site->slug . '.' . $site->siteDomain()),
            'initials' => $this->initials($site->name),
            'hosting' => $site->isDedicated() ? 'Dedicated' : 'Shared',
            'plan' => $this->plan($site),
            'health' => $this->health($site, $production),
            'deploy' => $this->deploy($deployment),
            'needs' => $this->needs($site, $deployment, $queued, $security),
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
            'active' => 'Live, £' . number_format(config()->integer('lifna.base_price_pence') / 100, 0) . ' a month',
            'exempt' => 'No billing',
            'server' => 'Included with server',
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

        return $days > 0 ? 'Trial, ' . $days . ' ' . str('day')->plural($days) . ' left' : 'Trial';
    }

    /** @return array{tone: string, label: string} */
    private function health(Site $site, mixed $production): array
    {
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
    private function deploy(?Deployment $deployment): array
    {
        if (! $deployment instanceof Deployment) {
            return ['tone' => 'neutral', 'icon' => 'lucide:circle-dashed', 'label' => 'No deployments yet', 'when' => null];
        }

        $when = $this->ago($deployment->finished_at ?? $deployment->started_at ?? $deployment->created_at);

        return match ($deployment->status) {
            'running' => ['tone' => 'running', 'icon' => 'lucide:loader', 'label' => 'Building now', 'when' => $deployment->started_at ? 'started ' . $this->ago($deployment->started_at) : null],
            'failed' => ['tone' => 'danger', 'icon' => 'lucide:circle-x', 'label' => 'Deployment failed', 'when' => $when],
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
    private function needs(Site $site, ?Deployment $deployment, int $queued, int $security): array
    {
        $needs = [];

        if ($site->status === 'failed') {
            $needs[] = ['key' => 'setup-failed', 'icon' => 'lucide:circle-x', 'text' => 'Setting up this site did not finish.', 'action' => 'See what failed', 'href' => route('sites.show', $site->slug)];
        } elseif ($deployment?->status === 'failed') {
            $needs[] = ['key' => 'deploy-failed', 'icon' => 'lucide:circle-x', 'text' => 'The last deployment to Production failed.', 'action' => 'View log', 'href' => route('deployments.show', [$site->slug, $deployment->id])];
        }

        if ($security > 0) {
            $needs[] = ['key' => 'security-updates', 'icon' => 'lucide:shield-alert', 'text' => $security . ' security ' . str('update')->plural($security) . ' to review.', 'action' => 'Review', 'href' => route('security-updates.index', $site->slug)];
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
