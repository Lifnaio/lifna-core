<?php

namespace App\Services;

use App\Models\Site;

/**
 * The "Site status" list on a site's overview: one line each for the site, its last production deployment,
 * backups, security updates and domains. Items that need a person carry a note and a link to the right page.
 */
class SiteStatusSummary
{
    /** @return list<array<string, mixed>> */
    public function for(Site $site): array
    {
        $production = $site->productionEnvironment;
        $items = [$this->site($site)];

        if ($production) {
            $items[] = $this->deployment($site, $production->id);
            $items[] = $this->backups($site, $production->id, route('environments.show', [$site->slug, $production->slug]) . '#backups');
        }

        $items[] = $this->security($site);

        if ($domains = $this->domains($site)) {
            $items[] = $domains;
        }

        return $items;
    }

    /** @return array<string, mixed> */
    private function site(Site $site): array
    {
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
    private function deployment(Site $site, int $environmentId): array
    {
        $deployment = $site->deployments()->where('environment_id', $environmentId)->first();
        $item = ['name' => 'Last deployment', 'icon' => 'lucide:rocket'];

        if (! $deployment) {
            return $item + ['status' => 'pending', 'state' => 'None yet'];
        }

        $when = ($deployment->finished_at ?? $deployment->started_at ?? $deployment->created_at)?->diffForHumans();

        return $item + match ($deployment->status) {
            'success' => ['status' => 'success', 'state' => 'Succeeded', 'detail' => $when],
            'failed' => [
                'status' => 'danger', 'state' => 'Failed', 'detail' => $when,
                'note' => 'The last deployment to Production failed. The previous version is still running.',
                'href' => route('deployments.show', [$site->slug, $deployment->id]),
            ],
            'running' => ['status' => 'running', 'state' => 'Building now', 'detail' => $when],
            'pending' => ['status' => 'running', 'state' => 'Starting', 'detail' => $when],
            'queued' => [
                'status' => 'warning', 'state' => 'Waiting for release', 'detail' => $when,
                'note' => 'A change is waiting to be released to Production.',
                'href' => route('deployments.index', $site->slug),
            ],
            default => ['status' => 'neutral', 'state' => ucfirst((string) $deployment->status), 'detail' => $when],
        };
    }

    /** @return array<string, mixed> */
    private function backups(Site $site, int $environmentId, string $href): array
    {
        $latest = $site->backups()->where('environment_id', $environmentId)->whereIn('status', ['complete', 'failed'])->first();
        $item = ['name' => 'Backups', 'icon' => 'lucide:archive'];

        if (! $latest) {
            return $item + ['status' => 'pending', 'state' => 'None yet'];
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
    private function security(Site $site): array
    {
        $open = $site->openPilotTasks()->count();
        $item = ['name' => 'Security', 'icon' => 'lucide:shield-check'];

        return $open === 0
            ? $item + ['status' => 'success', 'state' => 'No updates waiting']
            : $item + [
                'status' => 'warning',
                'state' => $open . ' ' . str('update')->plural($open) . ' to review',
                'note' => $open . ' security ' . str('update')->plural($open) . ' ' . ($open === 1 ? 'is' : 'are') . ' waiting for review.',
                'href' => route('security-updates.index', $site->slug),
            ];
    }

    /** @return array<string, mixed>|null */
    private function domains(Site $site): ?array
    {
        $domains = $site->domains()->get();
        if ($domains->isEmpty()) {
            return null;
        }

        $verified = $domains->where('verified', true)->count();
        $item = ['name' => 'Domains', 'icon' => 'lucide:link', 'state' => $verified . ' of ' . $domains->count() . ' connected'];

        if ($verified === $domains->count()) {
            return $item + ['status' => 'success'];
        }

        $waiting = $domains->firstWhere('verified', false);

        return $item + ['status' => 'warning', 'note' => $waiting->domain . ' is waiting for its DNS record.', 'href' => route('sites.settings', $site->slug) . '#domains'];
    }
}
