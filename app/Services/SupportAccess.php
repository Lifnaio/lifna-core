<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Site;
use App\Models\SupportAccessEvent;
use App\Models\SupportAccessGrant;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Lets Lifna administrators open a customer's site only while that customer allows it, and records what they opened.
 * SitePolicy is the only caller of permits(), so the website, API, CLI and queued jobs all follow the same rule.
 */
class SupportAccess
{
    /** Hours a customer can choose from. */
    public const array DURATIONS = [1 => '1 hour', 24 => '24 hours', 72 => '3 days', 168 => '7 days'];

    private const int REPEAT_MINUTES = 10;

    private const array LABELS = [
        'sites.show' => 'Site overview',
        'sites.environments' => 'Environments',
        'environments.show' => 'Environment',
        'environments.env-vars' => 'Variables',
        'sites.env-vars' => 'Variables',
        'environments.reveal-env-var' => 'Value of a variable',
        'environments.export-env-vars' => 'Variables, exported',
        'environments.drupal-logs' => 'Drupal logs',
        'environments.issues' => 'Errors',
        'environments.issues.show' => 'Error details',
        'environments.db-console' => 'Database console',
        'environments.db-console.run' => 'Database query',
        'environments.console-run' => 'Console command',
        'environments.console-result' => 'Console command output',
        'environments.shell-start' => 'Console session',
        'environments.admin-login' => 'Drupal admin sign-in link',
        'sites.backups' => 'Backups',
        'backups.download' => 'Backup download',
        'backups.restore' => 'Backup restore',
        'backups.store' => 'New backup',
        'exports.create' => 'Data exports',
        'exports.store' => 'New data export',
        'exports.show' => 'Data export',
        'exports.download' => 'Data export download',
        'deployments.index' => 'Deployments',
        'deployments.show' => 'Deployment',
        'deployments.log' => 'Deployment log',
        'deployments.queue-status' => 'Deployments waiting',
        'deployments.deploy' => 'New deployment',
        'actions.index' => 'Activity',
        'actions.show' => 'Activity details',
        'actions.json' => 'Activity details',
        'sites.settings' => 'Settings',
        'sites.support-access' => 'Support access page',
        'sites.staging-server.update' => 'Staging server setting',
        'api.cli.sites.show' => 'Site details, from the CLI',
        'api.cli.environments.shell' => 'Console session, from the CLI',
        'api.ddev.environments.pull-database' => 'Database copy, from the CLI or DDEV',
        'api.ddev.environments.pull-files' => 'Files copy, from the CLI or DDEV',
    ];

    public function __construct(private readonly ActionRecorder $actions) {}

    public function activeFor(Site $site): ?SupportAccessGrant
    {
        return SupportAccessGrant::query()->active()->where('site_id', $site->id)->latest('id')->first();
    }

    public function grant(Site $site, User $by, int $hours, ?string $note = null): SupportAccessGrant
    {
        return DB::transaction(function () use ($site, $by, $hours, $note): SupportAccessGrant {
            // The newest choice replaces the last one, so shortening the time works as well as extending it.
            $this->close($site, $by);
            $grant = SupportAccessGrant::create([
                'site_id' => $site->id,
                'granted_by_id' => $by->id,
                'note' => $note,
                'expires_at' => now()->addHours($hours),
            ]);
            $this->actions->start('audit', $site, null, $by, 'Gave Lifna support access for ' . (self::DURATIONS[$hours] ?? "{$hours} hours"))->succeed('Done.');

            return $grant;
        });
    }

    public function end(Site $site, User $by): bool
    {
        return DB::transaction(function () use ($site, $by): bool {
            if ($this->close($site, $by) === 0) {
                return false;
            }
            $this->actions->start('audit', $site, null, $by, 'Ended Lifna support access')->succeed('Done.');

            return true;
        });
    }

    /**
     * Whether an administrator may use this site now. Every yes is written to the customer's log first, so if the log
     * can't be written nothing is shown.
     */
    public function permits(User $user, Site $site): bool
    {
        if (! $user->isAdmin()) {
            return false;
        }
        $grant = $this->activeFor($site);
        if (! $grant instanceof SupportAccessGrant) {
            return false;
        }
        $this->record($grant, $user, request());

        return true;
    }

    private function close(Site $site, User $by): int
    {
        return SupportAccessGrant::query()->active()->where('site_id', $site->id)
            ->update(['ended_at' => now(), 'ended_by_id' => $by->id]);
    }

    private function record(SupportAccessGrant $grant, User $user, Request $request): void
    {
        $route = $request->route();
        // One request asks the policy several times. A queue worker has no route and shares one request between jobs.
        $key = "support_access.{$grant->id}.{$user->id}";
        if ($route instanceof Route) {
            if ($request->attributes->has($key)) {
                return;
            }
            $request->attributes->set($key, true);
        }

        $description = $this->describe($route instanceof Route ? $route : null);
        $isChange = $route instanceof Route && ! $request->isMethodSafe();
        $recent = $isChange ? null : SupportAccessEvent::query()
            ->where('support_access_grant_id', $grant->id)
            ->where('user_id', $user->id)
            ->where('is_change', false)
            ->where('description', $description)
            ->where('created_at', '>=', now()->subMinutes(self::REPEAT_MINUTES))
            ->latest('id')->first();

        if ($recent instanceof SupportAccessEvent) {
            $recent->increment('times');

            return;
        }

        SupportAccessEvent::create([
            'support_access_grant_id' => $grant->id,
            'site_id' => $grant->site_id,
            'user_id' => $user->id,
            'description' => $description,
            'is_change' => $isChange,
        ]);
    }

    private function describe(?Route $route): string
    {
        if (! $route instanceof Route) {
            return 'Background job started by Lifna';
        }
        $name = (string) $route->getName();
        $label = self::LABELS[$name] ?? Str::ucfirst(Str::lower(Str::headline(str_replace('.', ' ', $name))));
        $details = array_filter([$route->parameter('envSlug'), $name === 'environments.reveal-env-var' ? $route->parameter('key') : null], is_string(...));

        return Str::limit($label . ($details === [] ? '' : ' (' . implode(', ', $details) . ')'), 250);
    }
}
