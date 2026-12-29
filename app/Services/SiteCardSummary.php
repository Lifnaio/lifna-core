<?php

namespace App\Services;

use App\Enums\PilotTaskState;
use App\Models\Backup;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\PilotTask;
use App\Models\Server;
use App\Models\Site;
use App\Models\SiteDomain;
use App\Models\UsageRecord;
use App\Models\User;
use App\Services\Demo\DemoMode;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;

/**
 * What a site card shows on the sites list. Health, the last deployment and what is waiting for a person are
 * separate facts: none is worked out from another, so a healthy site can still have something to review.
 * What needs a person is worked out here only, so the sites list, its filter and the site's own page always agree.
 *
 * @phpstan-type SiteCard array{host: string, initials: string, hosting: string, plan: ?string, health: array{tone: string, label: string}, deploy: array{tone: string, icon: string, label: string, when: ?string, at: int}, needs: list<array{key: string, icon: string, short: string, text: string, action: string, href: string}>, server: array{name: string, meters: array<string, int>}|null, server_name: ?string}
 */
class SiteCardSummary
{
    // A server this full can stop the sites on it from deploying or saving files.
    private const int SERVER_FULL_PERCENT = 90;

    /** @var array<int, Deployment|null> Latest deployment by environment id, read once for a whole list. */
    private array $latest = [];

    /** @var array<int, bool> Whether each environment has ever deployed, read once for a whole list. */
    private array $deployed = [];

    /** @var array<int, array{ready: int, blocked: int}> Security updates waiting for a person, read once for a whole list. */
    private array $updates = [];

    /** @var array<int, string> The environment whose changes wait for release, by site id, read once for a whole list. */
    private array $waitingIn = [];

    /** @var array<int, int> Open errors by production environment, read once for a whole list. */
    private array $errors = [];

    /** @var array<int, Backup|null> Latest finished backup by production environment, read once for a whole list. */
    private array $backups = [];

    /** @var array<int, string|null> The first domain waiting for DNS, by site id, read once for a whole list. */
    private array $waitingDomains = [];

    public function __construct(
        private readonly EndOfLifeService $endOfLife,
        private readonly PilotSecurityStatus $securityStatus,
        private readonly RadarService $radar,
        private readonly SiteMigration $migration,
    ) {}

    /**
     * Reads the deployments for a whole list at once, so a workspace with 100 sites costs the same queries as one with five.
     *
     * @param  Collection<int, Site>  $sites
     */
    public function preload(Collection $sites): void
    {
        $ids = $sites->flatMap(fn (Site $site): array => $site->environments->whereInstanceOf(Environment::class)->where('type', 'production')->map(fn (Environment $environment): int => $environment->id)->all())->values()->all();
        $this->latest = array_fill_keys($ids, null);
        $this->deployed = array_fill_keys($ids, false);

        // Newest waiting change first, then the newest that ran, so one that ran always wins.
        foreach (['=', '!='] as $queued) {
            Deployment::query()
                ->whereIn('id', Deployment::query()->selectRaw('max(id)')->whereIn('environment_id', $ids)->where('status', $queued, 'queued')->groupBy('environment_id'))
                ->get(['id', 'site_id', 'environment_id', 'status', 'started_at', 'finished_at', 'created_at'])
                ->each(function (Deployment $deployment): void {
                    $this->latest[$deployment->environment_id] = $deployment;
                });
        }
        Deployment::query()->whereIn('environment_id', $ids)->where('status', 'success')->select('environment_id')->distinct()->get()
            ->each(function (Deployment $deployment): void {
                $this->deployed[$deployment->environment_id] = true;
            });

        $this->errors = $this->radar->activeIssueCounts($ids);
        $this->backups = array_fill_keys($ids, null);
        Backup::query()->whereIn('id', Backup::query()->selectRaw('max(id)')->whereIn('environment_id', $ids)->whereIn('status', ['complete', 'failed'])->groupBy('environment_id'))
            ->get(['id', 'environment_id', 'status', 'created_at'])
            ->each(function (Backup $backup): void {
                $this->backups[(int) $backup->environment_id] = $backup;
            });

        foreach ($sites as $site) {
            $this->waitingIn[$site->id] = '';
            $this->waitingDomains[$site->id] = null;
        }
        SiteDomain::query()->whereIn('site_id', array_keys($this->waitingDomains))->where('verified', false)->latest('id')->get(['id', 'site_id', 'domain'])
            ->each(function (SiteDomain $domain): void {
                $this->waitingDomains[$domain->site_id] = $domain->domain;
            });
        // Production last, so it wins when several environments have something waiting.
        Environment::query()->whereIn('site_id', array_keys($this->waitingIn))->where('type', '!=', 'update')->whereHas('pendingDeployments')->get(['id', 'site_id', 'slug', 'type'])
            ->sortBy(fn (Environment $environment): bool => $environment->isProduction())
            ->each(function (Environment $environment): void {
                $this->waitingIn[$environment->site_id] = $environment->slug;
            });

        $this->updates = array_fill_keys($sites->map(fn (Site $site): int => $site->id)->all(), ['ready' => 0, 'blocked' => 0]);
        PilotTask::query()->whereIn('site_id', array_keys($this->updates))->whereIn('state', [PilotTaskState::ReadyForReview, PilotTaskState::NeedsReview])->get(['site_id', 'state'])
            ->each(function (PilotTask $task): void {
                $this->updates[$task->site_id][$task->state === PilotTaskState::NeedsReview ? 'blocked' : 'ready']++;
            });
    }

    /** @return SiteCard */
    public function for(Site $site): array
    {
        $production = $site->relationLoaded('environments')
            ? $site->environments->firstWhere('type', 'production')
            : $site->productionEnvironment;
        $deployment = match (true) {
            ! $production instanceof Environment => null,
            array_key_exists($production->id, $this->latest) => $this->latest[$production->id],
            default => Deployment::query()->where('site_id', $site->id)->where('environment_id', $production->id)
                // A change waiting for release has not deployed, so it only counts when nothing has.
                ->orderByRaw("status = 'queued'")->latest()->first(),
        };
        $everDeployed = $production instanceof Environment
            && ($this->deployed[$production->id] ?? Deployment::query()->where('environment_id', $production->id)->where('status', 'success')->exists());
        $needsInstaller = $site->status === 'active' && $production instanceof Environment && $production->drupal_installed_at === null && $deployment === null;
        $queued = (int) ($site->queued_deployments_count ?? $site->queuedDeployments()->count());
        $security = $this->updates[$site->id] ?? $this->securityStatus->counts($site);

        return [
            'host' => $site->primaryDomain->domain ?? ($site->custom_domain ?: $site->slug . '.' . $site->siteDomain()),
            'initials' => $this->initials($site->name),
            'hosting' => $site->isDedicated() || $this->hostingServer($site, $production) instanceof Server ? 'Your server' : 'Lifna’s server',
            'plan' => $this->plan($site),
            'health' => $this->health($site, $production, $everDeployed, $needsInstaller),
            'deploy' => $this->deploy($deployment, $everDeployed),
            'needs' => $this->needs($site, $production, $deployment, $everDeployed, $needsInstaller, $queued, $security),
            'server' => $this->server($site),
            'server_name' => $this->hostingServer($site, $production)?->name,
        ];
    }

    /** The machine the live site is on, when it is one the customer owns. Lifna's own servers are not named. */
    private function hostingServer(Site $site, mixed $production): ?Server
    {
        $server = $site->isDedicated() ? $site->server : ($production instanceof Environment ? $production->server : null);

        return $server instanceof Server && ($site->isDedicated() || $server->user_id === $site->user_id) ? $server : null;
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

    /** @return array{tone: string, icon: string, label: string, when: ?string, at: int} */
    private function deploy(?Deployment $deployment, bool $everDeployed = true): array
    {
        if (! $deployment instanceof Deployment) {
            return ['tone' => 'neutral', 'icon' => 'lucide:circle-dashed', 'label' => 'No deployments yet', 'when' => null, 'at' => 0];
        }

        $moment = $deployment->finished_at ?? $deployment->started_at ?? $deployment->created_at;
        $when = $this->ago($moment);

        return ['at' => $moment instanceof DateTimeInterface ? $moment->getTimestamp() : 0] + match ($deployment->status) {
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

    /**
     * @param  array{ready: int, blocked: int, ...}  $security
     * @return list<array{key: string, icon: string, short: string, text: string, action: string, href: string}>
     */
    private function needs(Site $site, mixed $production, ?Deployment $deployment, bool $everDeployed, bool $needsInstaller, int $queued, array $security): array
    {
        $needs = [];

        if ($site->status === 'failed') {
            $needs[] = ['key' => 'setup-failed', 'icon' => 'lucide:circle-x', 'short' => 'Setup failed', 'text' => 'Setting up this site did not finish.', 'action' => 'See what failed', 'href' => route('sites.show', $site->slug)];
        }

        // Only a site that has been live can stop answering; before that the steps below say what is missing.
        if ($site->status === 'active' && $production instanceof Environment && $production->hasGoneLive() && $production->last_health_check_at !== null && ! $production->health_ok) {
            $needs[] = ['key' => 'not-responding', 'icon' => 'lucide:circle-x', 'short' => 'Not responding', 'text' => 'Production did not answer its last health check.' . (filled($production->health_message) ? ' ' . rtrim((string) $production->health_message, '.') . '.' : ''), 'action' => 'Open monitoring', 'href' => route('sites.radar', [$site->slug, 'env' => $production->slug])];
        }

        if ($deployment?->status === 'failed') {
            $needs[] = $everDeployed
                ? ['key' => 'deploy-failed', 'icon' => 'lucide:circle-x', 'short' => 'Last deployment failed', 'text' => 'The last deployment to Production failed. The previous version is still live.', 'action' => 'View log', 'href' => route('deployments.show', [$site->slug, $deployment->id])]
                : ['key' => 'deploy-failed', 'icon' => 'lucide:circle-x', 'short' => 'First deployment failed', 'text' => 'The first deployment did not finish, so the site is not live yet.', 'action' => 'See what failed', 'href' => route('deployments.show', [$site->slug, $deployment->id])];
        }

        if ($production instanceof Environment && $deployment?->status !== 'failed' && $this->migration->needsData($site, $production)) {
            $needs[] = ['key' => 'bring-data', 'icon' => 'lucide:database', 'short' => 'Database and files needed', 'text' => 'The code is here, but the database and files are not, so visitors see the Drupal installer.', 'action' => 'Add them', 'href' => Gate::allows('update', $site) ? route('exports.create', [$site->slug, 'tab' => 'import', 'env' => $production->slug]) : route('sites.show', $site->slug)];
        } elseif ($needsInstaller && $production instanceof Environment) {
            $needs[] = ['key' => 'installer', 'icon' => 'lucide:wrench', 'short' => 'Drupal setup not finished', 'text' => 'The Drupal installer has not been completed, so visitors see the setup page.', 'action' => 'Open installer', 'href' => route('environments.open', [$site->slug, $production->slug])];
        }

        if ($security['blocked'] > 0) {
            $words = $security['blocked'] . ' security ' . str('update')->plural($security['blocked']) . ' blocked';
            $needs[] = ['key' => 'security-blocked', 'icon' => 'lucide:shield-alert', 'short' => $words, 'text' => $words . '. Lifna stopped and needs someone to look.', 'action' => 'See why', 'href' => route('security-updates.index', $site->slug)];
        }

        if ($security['ready'] > 0) {
            $words = $security['ready'] . ' security ' . str('update')->plural($security['ready']);
            $needs[] = ['key' => 'security-updates', 'icon' => 'lucide:shield-alert', 'short' => $words . ' to review', 'text' => $words . ' to review.', 'action' => 'Review', 'href' => route('security-updates.index', $site->slug)];
        }

        $ended = $this->endOfLife->endedDrupalMajor($site);
        if ($ended !== null) {
            $needs[] = ['key' => 'drupal-end-of-life', 'icon' => 'lucide:shield-x', 'short' => "Drupal {$ended['major']} is out of support", 'text' => "Drupal {$ended['major']} reached end of life and gets no more security fixes." . ($ended['target'] !== null ? " Upgrade to Drupal {$ended['target']}." : ''), 'action' => 'How to upgrade', 'href' => route('docs.guides.show', 'upgrade-drupal')];
        }

        if ($queued > 0) {
            $needs[] = ['key' => 'deploy-ready', 'icon' => 'lucide:rocket', 'short' => $queued . ' ' . str('change')->plural($queued) . ' to release', 'text' => $queued . ' ' . ($queued === 1 ? 'change is' : 'changes are') . ' waiting to be released.', 'action' => 'Review release', 'href' => route('deployments.index', array_filter([$site->slug, 'env' => $this->waitingEnvironment($site)]))];
        }

        $server = $this->hostingServer($site, $production);
        if ($server instanceof Server) {
            $user = auth()->user();
            $href = $user instanceof User && $server->isVisibleTo($user) ? route('servers.show', $server) : route('sites.show', $site->slug);
            $full = collect(['memory' => 'memory', 'disk' => 'disk space'])->filter(fn (string $label, string $resource): bool => $server->usagePercent($resource) >= self::SERVER_FULL_PERCENT);
            if ($server->status === 'offline') {
                $needs[] = ['key' => 'server-offline', 'icon' => 'lucide:server-off', 'short' => 'Server offline', 'text' => "Lifna can't reach its server, {$server->name}.", 'action' => 'Open server', 'href' => $href];
            } elseif ($full->isNotEmpty()) {
                $needs[] = ['key' => 'server-full', 'icon' => 'lucide:server', 'short' => "Server almost out of {$full->join(' and ')}", 'text' => "Its server, {$server->name}, is almost out of {$full->join(' and ')}.", 'action' => 'Open server', 'href' => $href];
            }
        }

        if ($production instanceof Environment) {
            $errors = $this->errors[$production->id] ?? $this->radar->activeIssueCount($site, $production);
            if ($errors > 0) {
                $words = $errors . ' open ' . str('error')->plural($errors);
                $needs[] = ['key' => 'errors', 'icon' => 'lucide:bug', 'short' => $words, 'text' => 'Seen on Production in the last day.', 'action' => 'See errors', 'href' => route('sites.radar', [$site->slug, 'env' => $production->slug])];
            }

            $backup = $this->lastBackup($production);
            // Backups run nightly, so a day and a half without one means one was missed. Demo backups are not taken nightly.
            $missed = $backup?->created_at?->lt(now()->subHours(36)) === true && ! DemoMode::enabled();
            if ($everDeployed && $backup instanceof Backup && ($backup->status === 'failed' || $missed)) {
                $failed = $backup->status === 'failed';
                $needs[] = ['key' => 'backup', 'icon' => 'lucide:archive-x', 'short' => $failed ? 'Last backup failed' : 'Backups out of date', 'text' => $failed ? 'The most recent backup of Production failed.' : 'Production has not been backed up since ' . $backup->created_at?->diffForHumans() . '.', 'action' => 'Open backups', 'href' => route('sites.backups', [$site->slug, 'env' => $production->slug])];
            }
        }

        $domain = array_key_exists($site->id, $this->waitingDomains) ? $this->waitingDomains[$site->id] : $site->domains()->where('verified', false)->first()?->domain;
        if (is_string($domain)) {
            $needs[] = ['key' => 'domain', 'icon' => 'lucide:link', 'short' => 'Domain not connected', 'text' => "{$domain} is waiting for its DNS record.", 'action' => 'Set up DNS', 'href' => Gate::allows('update', $site) ? route('sites.domains', $site->slug) : route('sites.show', $site->slug)];
        }

        $usage = $site->currentUsage;
        if ($usage instanceof UsageRecord && $usage->over_limit) {
            $needs[] = ['key' => 'over-limit', 'icon' => 'lucide:triangle-alert', 'short' => 'Over its usage limit', 'text' => 'This site is over its usage limit.', 'action' => 'See usage', 'href' => route('sites.usage', $site->slug)];
        }

        if ($site->status === 'billing_required') {
            $needs[] = ['key' => 'billing', 'icon' => 'lucide:credit-card', 'short' => 'Billing needed', 'text' => 'Billing is needed to keep the custom domain live.', 'action' => 'Set up billing', 'href' => route('sites.settings', $site->slug)];
        }

        return $needs;
    }

    private function lastBackup(Environment $production): ?Backup
    {
        return array_key_exists($production->id, $this->backups)
            ? $this->backups[$production->id]
            : Backup::query()->where('environment_id', $production->id)->whereIn('status', ['complete', 'failed'])->latest('id')->first();
    }

    private function waitingEnvironment(Site $site): ?string
    {
        return $this->waitingIn[$site->id] ?? Environment::query()->whereBelongsTo($site)->where('type', '!=', 'update')->whereHas('pendingDeployments')
            ->orderByRaw("type = 'production' desc")->first()?->slug;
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
