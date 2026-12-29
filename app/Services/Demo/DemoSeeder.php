<?php

declare(strict_types=1);

namespace App\Services\Demo;

use App\Enums\TeamRole;
use App\Models\Action;
use App\Models\Agency;
use App\Models\BillingDeal;
use App\Models\Environment;
use App\Models\EnvironmentWorker;
use App\Models\ErrorIssue;
use App\Models\LocalAccessToken;
use App\Models\PerformanceHour;
use App\Models\PerformanceRoute;
use App\Models\Server;
use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use App\Services\Billing\PlanCatalogue;
use App\Services\LocalAccessTokenService;
use App\Services\PerformanceService;
use App\Services\PodSiteProvisioningService;
use App\Services\TeamService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/**
 * The example world a demo install starts with: the sites, server, team and people from the approved
 * mockups, with enough history on each page to try every workflow. Nothing real sits behind any of it.
 *
 * @phpstan-type DemoAccount array{role: string, name: string, email: string, password: string}
 */
class DemoSeeder
{
    public const string OWNER = 'owner';

    public const array CAPABILITIES = [
        PodSiteProvisioningService::ENSURE, PodSiteProvisioningService::GIT_FETCH, PodSiteProvisioningService::DATABASE,
        PodSiteProvisioningService::EXEC, PodSiteProvisioningService::GIT_PUSH, PodSiteProvisioningService::REFRESH_RUNNER,
    ];

    private Carbon $now;

    // The server the owner's older sites already run on. Lifna's pooled hosting was given to the account
    // that owns those sites, so it is theirs now and new sites go on a server of their own.
    private ?Server $pooled = null;

    private Server $own;

    /** @var list<DemoAccount> */
    private array $accounts = [];

    public function __construct(
        private readonly TeamService $teams,
        private readonly PlanCatalogue $catalogue,
        private readonly DemoWorkspaces $workspaces,
    ) {}

    public static function alreadySeeded(): bool
    {
        return User::withTrashed()->where('email', DemoMode::email(self::OWNER))->exists();
    }

    /**
     * @return list<DemoAccount>
     */
    public function seed(): array
    {
        $this->now = now();
        $this->accounts = [];

        DB::transaction(function (): void {
            foreach (['admin', 'agency', 'customer'] as $role) {
                Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
            }

            $owner = $this->account('Team owner, owns every example site', self::OWNER, 'Ava Morgan', 'customer', ['pm_type' => 'visa', 'pm_last_four' => '4242', 'company_name' => 'Meridian Studio']);
            $admin = $this->account('Team admin', 'admin', 'Priya Shah', 'customer');
            $developer = $this->account('Team developer', 'developer', 'Tom Reed', 'customer');
            $viewer = $this->account('Team viewer, read only', 'viewer', 'Fernhill Dental office', 'customer');
            $this->account('New customer with no sites (first visit)', 'new', 'Jo Newman', 'customer');
            $agencyOwner = $this->account('Agency owner', 'agency', 'Lantern Digital', 'agency');
            $client = $this->account('Agency client', 'client', 'Upland Rambles', 'customer');
            $support = $this->account('Lifna platform admin (support)', 'support', 'Lifna Support', 'admin');
            $support->assignRole('admin');

            $team = $this->team($owner, $admin, $developer, $viewer);
            // This account is on the older per-site plan, whose servers came before workspace plans.
            $billing = $this->catalogue->billingEnabled();
            config(['lifna.plans.billing_enabled' => false]);
            $server = $this->server($owner);
            $this->sites($owner, $team, $server, $developer);
            $this->agency($agencyOwner, $client);
            $this->support($owner, $support);
            config(['lifna.plans.billing_enabled' => $billing]);
            if ($billing) {
                $this->workspaces->seed($this->account('Workspace plans: switch workspace to change billing state', 'billing', 'Nadia Frost', 'customer'));
            }
            $this->interest();
        });

        return $this->accounts;
    }

    /** @param  array<string, mixed>  $extra */
    private function account(string $role, string $localPart, string $name, string $type, array $extra = []): User
    {
        $configured = config('lifna.demo.password');
        $password = is_string($configured) && strlen($configured) >= 16 ? $configured : Str::password(20, symbols: false);

        $user = new User;
        $user->forceFill($extra + [
            'name' => $name, 'email' => DemoMode::email($localPart), 'password' => Hash::make($password), 'account_type' => $type,
            'email_verified_at' => $this->now, 'terms_accepted_at' => $this->now->copy()->subMonths(9), 'privacy_accepted_at' => $this->now->copy()->subMonths(9),
            'terms_version' => config('lifna.legal.terms_version'),
            'created_at' => $this->now->copy()->subMonths(9),
        ])->save();
        $user->assignRole($type);

        $this->accounts[] = ['role' => $role, 'name' => $name, 'email' => $user->email, 'password' => $password];

        return $user;
    }

    private function team(User $owner, User $admin, User $developer, User $viewer): Team
    {
        $team = $this->teams->create($owner, 'Meridian Studio');
        foreach ([[$admin, TeamRole::Admin, 250], [$developer, TeamRole::Developer, 110], [$viewer, TeamRole::Viewer, 30]] as [$member, $role, $daysAgo]) {
            $team->members()->attach($member->id, ['role' => $role, 'created_at' => $this->now->copy()->subDays($daysAgo), 'updated_at' => $this->now]);
        }
        $team->invitations()->create([
            'email' => DemoMode::email('freelancer'), 'role' => TeamRole::Developer, 'token_hash' => hash('sha256', Str::random(40)),
            'invited_by' => $owner->id, 'expires_at' => $this->now->copy()->addDays(5),
        ]);

        return $team;
    }

    private function server(User $owner): Server
    {
        $shared = new Server;
        $shared->forceFill([
            'name' => 'meridian-01', 'slug' => 'meridian-01', 'pool' => 'shared', 'provider' => 'hetzner', 'status' => 'active',
            'user_id' => $owner->id, 'provider_server_type' => 'cx33', 'provider_location' => 'fsn1', 'monthly_price_pence' => 3279,
            'public_ipv4' => '203.0.113.10', 'last_heartbeat_at' => $this->now, 'pod_version' => 'demo', 'capabilities' => self::CAPABILITIES,
            'capacity' => ['cpu_cores' => 16, 'memory_bytes' => 64 * 1024 ** 3, 'memory_used_bytes' => 22 * 1024 ** 3, 'disk_bytes' => 640 * 1024 ** 3, 'disk_used_bytes' => 210 * 1024 ** 3],
        ])->save();
        $this->pooled = $shared;

        $server = new Server;
        $server->forceFill([
            'name' => 'fernhill-01', 'slug' => 'fernhill-01', 'pool' => 'dedicated', 'provider' => 'hetzner', 'status' => 'active',
            'user_id' => $owner->id, 'provider_server_type' => 'cx43', 'provider_location' => 'nbg1', 'public_ipv4' => '203.0.113.24', 'last_heartbeat_at' => $this->now, 'pod_version' => 'demo',
            'reboot_required' => true, 'monthly_price_pence' => 5900, 'capabilities' => self::CAPABILITIES,
            'capacity' => ['cpu_cores' => 8, 'memory_bytes' => 16 * 1024 ** 3, 'memory_used_bytes' => 10 * 1024 ** 3, 'disk_bytes' => 160 * 1024 ** 3, 'disk_used_bytes' => 69 * 1024 ** 3],
        ])->save();

        // A machine the customer already had: its provider bills them, so Lifna has no price for it.
        $own = new Server;
        $own->forceFill([
            'name' => 'studio-01', 'slug' => 'studio-01', 'pool' => 'dedicated', 'provider' => 'manual', 'status' => 'active',
            'user_id' => $owner->id, 'public_ipv4' => '203.0.113.42', 'last_heartbeat_at' => $this->now, 'pod_version' => 'demo', 'capabilities' => self::CAPABILITIES,
            'capacity' => ['cpu_cores' => 4, 'memory_bytes' => 8 * 1024 ** 3, 'memory_used_bytes' => 3 * 1024 ** 3, 'disk_bytes' => 80 * 1024 ** 3, 'disk_used_bytes' => 18 * 1024 ** 3],
        ])->save();
        $this->own = $own;

        $rows = [];
        for ($i = 96; $i >= 0; $i--) {
            $rows[] = [
                'server_id' => $server->id, 'recorded_at' => $this->now->copy()->subMinutes($i * 15), 'cpu_cores' => 8,
                'load_1m' => round(1.2 + sin($i / 6) * 0.8, 2), 'cpu_percent' => round(22 + sin($i / 6) * 14, 1),
                'memory_percent' => round(61 + cos($i / 9) * 6, 1), 'disk_percent' => 43,
            ];
        }
        DB::table('server_usage_samples')->insert($rows);

        return $server;
    }

    private function serviceUsage(Server $server, Site $site, Environment $main, Environment $develop, Environment $preview): void
    {
        $name = 'lifna-' . $site->slug . '-';
        $services = [
            ['web', $main, $name . $main->slug, 4.2, 412, 2048],
            ['web', $develop, $name . $develop->slug, 0.8, 236, 1024],
            ['web', $preview, $name . $preview->slug, 0.3, 188, 1024],
            ['database', null, $name . 'db', 2.1, 624, 0],
            ['cache', null, $name . 'redis', 0.2, 58, 0],
        ];
        $rows = [];
        foreach ($services as $n => [$service, $env, $container, $cpu, $mb, $limitMb]) {
            for ($i = 167; $i >= 0; $i--) {
                $hour = $this->now->copy()->startOfHour()->subHours($i);
                // Busy in the afternoon, quiet at night.
                $day = 1 + sin(($hour->hour - 9) / 24 * 2 * M_PI) * 0.6 + sin($i * 1.7 + $n) * 0.1;
                $memory = (int) ($mb * (0.94 + $day * 0.06) * 1024 ** 2);
                $rows[] = [
                    'server_id' => $server->id, 'site_id' => $site->id, 'environment_id' => $env?->id, 'service' => $service, 'container' => $container,
                    'hour' => $hour, 'samples' => 12, 'cpu_total' => round($cpu * $day * 12, 2), 'cpu_max' => round($cpu * $day * 2.4, 2), 'cpu_last' => round($cpu * $day, 2),
                    'memory_total' => $memory * 12, 'memory_max' => (int) ($memory * 1.12), 'memory_last' => $memory, 'memory_limit' => $limitMb * 1024 ** 2,
                    'recorded_at' => $i === 0 ? $this->now : $hour->copy()->addMinutes(55),
                ];
            }
        }
        DB::table('service_usage_hours')->insert($rows);
    }

    private function sites(User $owner, Team $team, Server $server, User $developer): void
    {
        $base = ['user_id' => $owner->id, 'team_id' => $team->id];

        $kestrel = $this->site($base + [
            'name' => 'Kestrel Ceramics', 'slug' => 'kestrel-ceramics', 'billing_status' => 'active', 'billing_started_at' => $this->now->copy()->subDays(200),
            'redis_enabled' => true, 'pilot_security_updates_enabled' => true, 'last_backup_at' => $this->now->copy()->subHours(9),
        ]);
        $main = $this->environment($kestrel, 'main', 'production', 'main');
        $main->forceFill(['deploy_commands' => "drush updb -y\ndrush cim -y\ndrush deploy:hook -y\ndrush cr"])->save();
        // Test builds its own way but deploys like Production; the preview follows Test for both, like a new preview does.
        $develop = $this->environment($kestrel, 'develop', 'development', 'develop', [
            'source_environment_id' => $main->id, 'inherit_deploy_commands' => true, 'build_commands' => 'composer install --no-interaction --prefer-dist',
        ]);
        $preview = $this->environment($kestrel, 'pr-42-checkout-copy', 'preview', 'feature/checkout-copy', [
            'source_environment_id' => $develop->id, 'deploy_mode' => 'manual', 'inherit_build_commands' => true, 'inherit_deploy_commands' => true,
        ]);
        $this->serviceUsage($server, $kestrel, $main, $develop, $preview);
        $kestrel->forceFill(['build_steps' => [
            'production' => "# Theme assets\ncd web/themes/custom/kestrel\nnpm ci\nnpm run build",
            'development' => "# Theme assets with source maps\ncd web/themes/custom/kestrel\nnpm ci\nnpm run build:dev",
            'inherit' => ['preview'],
        ]])->save();
        $this->deployment($kestrel, $main, $developer, 'success', 'Add gift card product type', 9000);
        $this->deployment($kestrel, $main, $owner, 'success', 'Bump drupal/core to 11.2.4', 2900);
        $this->deployment($kestrel, $main, $owner, 'success', 'Update opening hours block', 300);
        $this->deployment($kestrel, $develop, $developer, 'failed', 'Wishlist view config', 160, 'webhook');
        $this->deployment($kestrel, $develop, $developer, 'success', 'Add wishlist to product page', 95, 'webhook');
        $this->deployment($kestrel, $preview, $developer, 'success', 'Rewrite checkout help text', 55, 'webhook');
        // A change waiting for someone to release it to the manually deployed Production.
        $this->deployment($kestrel, $main, $developer, 'queued', 'Seasonal banner and shipping note', 40, 'webhook');
        $this->domains($kestrel, [['kestrelceramics.example', true, true], ['www.kestrelceramics.example', false, false]]);
        $this->backups($kestrel, $main, $owner);
        $this->usage($kestrel, 8210, 1.9);
        $this->variables($kestrel, $main, $develop, $preview);
        $this->workers($main, $develop);
        $this->lifnaCron($kestrel, $main);
        $this->security($kestrel);
        $this->monitoring($main, true);
        $this->activity($kestrel, $main, $owner, $developer);
        $this->localProjects($kestrel, $main, $develop, $owner, $developer);

        $bramble = $this->site($base + [
            'name' => 'Bramble and Loaf Bakery', 'slug' => 'bramble-and-loaf', 'billing_status' => 'active', 'billing_started_at' => $this->now->copy()->subDays(120),
            'last_backup_at' => $this->now->copy()->subHours(9),
        ]);
        $wrenMain = $this->environment($bramble, 'main', 'production', 'main');
        // Paused, as when someone works on their own copy instead of this one.
        $this->environment($bramble, 'develop', 'development', 'develop', ['source_environment_id' => $wrenMain->id, 'status' => 'paused', 'health_ok' => false, 'health_message' => 'Paused from DDEV.']);
        $this->deployment($bramble, $wrenMain, $owner, 'success', 'New autumn menu page', 60 * 26);
        $this->domains($bramble, [['brambleandloaf.example', true, true]]);
        $this->backups($bramble, $wrenMain, $owner);
        $this->usage($bramble, 6940, 1.2);
        $this->scan($bramble, 'secure', 5);
        $this->monitoring($wrenMain, false);
        $deal = new BillingDeal(['kind' => BillingDeal::KIND_PERCENT, 'percent_off' => 20, 'reason' => 'Launch partner discount', 'ends_at' => $this->now->copy()->addMonths(4)]);
        $deal->dealable()->associate($bramble);
        $deal->save();

        $juniper = $this->site($base + [
            'name' => 'Juniper Lane Portfolio', 'slug' => 'juniper-lane', 'billing_status' => 'free', 'trial_ends_at' => $this->now->copy()->addDays(12),
        ]);
        // A trial whose first deployment failed: never live, so no health check has run yet.
        $juniperMain = $this->environment($juniper, 'main', 'production', 'main', ['health_ok' => false, 'last_health_check_at' => null, 'drupal_installed_at' => null, 'last_deploy_at' => null]);
        $this->deployment($juniper, $juniperMain, $owner, 'failed', 'First deployment', 35);
        // Never live, so no visitors: only the code and database it was given take up space.
        $this->usage($juniper, 0, 0.4);

        $fernhill = $this->site($base + [
            'name' => 'Fernhill Dental', 'slug' => 'fernhill-dental', 'hosting' => 'dedicated', 'server_id' => $server->id, 'billing_status' => 'server',
            'drupal_version' => '10.5.2',
        ]);
        $northMain = $this->environment($fernhill, 'main', 'production', 'main', ['server_id' => $server->id]);
        $northDevelop = $this->environment($fernhill, 'develop', 'development', 'develop', ['server_id' => $server->id, 'source_environment_id' => $northMain->id, 'status' => 'deploying']);
        $this->deployment($fernhill, $northMain, $owner, 'success', 'Appointment form validation', 1500);
        $this->deployment($fernhill, $northDevelop, $developer, 'success', 'New team page layout', 240, 'webhook');
        $this->deployment($fernhill, $northDevelop, $developer, 'running', 'Opening hours by practice', 1, 'webhook');
        $this->domains($fernhill, [['fernhilldental.example', true, true]]);
        $this->backups($fernhill, $northMain, $owner);
        // The daily count missed two days while the server was being resized; those days stay empty.
        $this->usage($fernhill, 1390, 2.1, [12, 13]);
        $this->scan($fernhill, 'failed', 4);

        // Just created on the server: nothing deployed or backed up yet, so its pages show their empty states.
        $saltmarsh = $this->site($base + [
            'name' => 'Saltmarsh Arts Festival', 'slug' => 'saltmarsh-arts', 'hosting' => 'dedicated', 'server_id' => $this->own->id, 'billing_status' => 'server',
            'created_at' => $this->now->copy()->subHours(3),
        ]);
        $this->environment($saltmarsh, 'main', 'production', 'main', ['server_id' => $this->own->id, 'drupal_installed_at' => null, 'last_deploy_at' => null]);

        // A trial site still building, with a long name.
        $driftwood = $this->site($base + [
            'name' => 'Driftwood Surf School and Coastal Adventures', 'slug' => 'driftwood-surf-school', 'billing_status' => 'free', 'status' => 'provisioning',
            'trial_ends_at' => $this->now->copy()->addDays(41), 'type' => 'new', 'drupal_package' => 'drupal/cms', 'git_remote_url' => null,
            'created_at' => $this->now->copy()->subMinutes(4),
        ]);
        $this->environment($driftwood, 'main', 'production', 'main', ['status' => 'provisioning', 'health_ok' => false, 'last_health_check_at' => null, 'drupal_installed_at' => null, 'last_deploy_at' => null]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function site(array $attributes): Site
    {
        $site = new Site;
        $site->forceFill($attributes + [
            'hosting' => 'shared', 'type' => 'github', 'git_provider' => 'github', 'git_default_branch' => 'main', 'git_develop_branch' => 'develop',
            'git_remote_url' => 'https://github.com/meridian-studio/' . (is_string($attributes['slug'] ?? null) ? $attributes['slug'] : 'site') . '.git', 'status' => 'active',
            'php_version' => config()->string('lifna.default_php_version'), 'drupal_version' => '11.2.4', 'auto_security_updates' => true,
            'last_deploy_at' => $this->now->copy()->subHours(5), 'created_at' => $this->now->copy()->subDays(220),
        ])->save();

        return $site;
    }

    /** @param  array<string, mixed>  $extra */
    private function environment(Site $site, string $slug, string $type, string $branch, array $extra = []): Environment
    {
        $prefix = ['production' => '', 'development' => 'develop.'][$type] ?? $slug . '.';
        $environment = new Environment;
        if (! array_key_exists('server_id', $extra) && ! $site->isDedicated() && $this->pooled?->user_id === $site->user_id) {
            $extra['server_id'] = $this->pooled->id;
        }
        // Lifna records where a copy lives once it has built it, and only offers Visit and Admin login from then on.
        $built = ! in_array($extra['status'] ?? 'active', ['provisioning', 'failed'], true);
        $environment->forceFill($extra + [
            'server_path' => $built ? 'demo-' . $site->slug . '-' . $slug . '-data' : null,
            'site_id' => $site->id, 'name' => $slug, 'slug' => $slug, 'type' => $type, 'branch' => $branch, 'status' => 'active',
            'is_primary' => $type === 'production', 'url' => 'https://' . $prefix . $site->slug . '.' . $site->siteDomain(),
            'health_ok' => true, 'last_health_check_at' => $this->now->copy()->subMinutes(2), 'php_version' => $site->php_version,
            'deploy_mode' => $type === 'production' ? 'manual' : 'auto', 'drupal_installed_at' => $this->now->copy()->subDays(200),
            'last_deploy_at' => $this->now->copy()->subHours(5), 'created_at' => $site->created_at,
        ])->save();

        return $environment;
    }

    // Same shape as DeploymentService's log ([time] step, then output), so the demo shows where a failed deploy stopped.
    private function deployLog(\Carbon\CarbonInterface $at, string $branch, string $status): string
    {
        $t = $at->copy();
        $lines = [];
        $add = function (int $seconds, string $line) use (&$t, &$lines): void {
            $t->addSeconds($seconds);
            $lines[] = '[' . $t->toTimeString() . '] ' . $line;
        };
        $add(0, 'Demo install: every step below is simulated and nothing ran on a server.');
        $add(1, "Fetching git origin and preflighting {$branch}...");
        $add(2, 'Composer platform preflight passed.');
        $add(1, 'Creating pre-deploy backup...');
        $add(9, 'Backup completed: database and files.');
        $add(1, "Resetting git checkout to {$branch}...");
        $add(3, 'Running composer install...');
        if ($status === 'running') {
            return implode("\n", $lines) . "\n";
        }
        $add(28, 'Installing dependencies from lock file (including require-dev)');
        $add(1, 'Generating optimized autoload files');
        $add(1, 'Preparing Drupal runtime config...');
        $add(2, 'Running drush updb...');
        $add(6, ' [success] No pending updates.');
        $add(1, 'Running drush cim...');
        if ($status === 'failed') {
            $add(3, 'drush cim FAILED:  [error]  Configuration views.view.products depends on the commerce_wishlist module that will not be installed after import.');
            $add(0, 'DEPLOYMENT FAILED: drush cim failed');
            $add(1, 'Stopped before Drupal was changed. Nothing after this step ran.');

            return implode("\n", $lines) . "\n";
        }
        $add(5, ' [notice] There are no changes to import.');
        $add(1, 'Running drush cr...');
        $add(4, ' [success] Cache rebuild complete.');
        $add(1, 'Running health checks...');
        $add(2, 'Health check passed: HTTP 200 in 182 ms.');
        $add(0, 'Deployment completed successfully.');

        return implode("\n", $lines) . "\n";
    }

    private function deployment(Site $site, Environment $environment, User $user, string $status, string $message, int $minutesAgo, string $trigger = 'manual'): void
    {
        $at = $this->now->copy()->subMinutes($minutesAgo);
        $hash = substr(hash('sha1', $site->slug . $message), 0, 40);
        $finished = in_array($status, ['queued', 'running'], true) ? null : $at->copy()->addSeconds(74);

        DB::table('deployments')->insert([
            'site_id' => $site->id, 'environment_id' => $environment->id, 'triggered_by' => $user->id, 'branch' => $environment->branch,
            'commit_hash' => $hash, 'commit_message' => $message, 'status' => $status, 'trigger' => $trigger,
            'log' => $status === 'queued' ? null : $this->deployLog($at, $environment->branch, $status),
            'started_at' => $status === 'queued' ? null : $at, 'finished_at' => $finished, 'duration_seconds' => $finished ? 74 : null,
            'created_at' => $at, 'updated_at' => $at,
        ]);

        // A real deploy is also recorded as an action, which is what the environment page's activity reads.
        if ($status !== 'queued') {
            DB::table('actions')->insert([
                'site_id' => $site->id, 'environment_id' => $environment->id, 'user_id' => $trigger === 'manual' ? $user->id : null, 'type' => 'deploy',
                'status' => $status, 'progress' => $status === 'running' ? 45 : 100,
                'message' => "Deploy {$environment->branch} to {$environment->name}" . (['failed' => ' failed.', 'running' => ' is running.'][$status] ?? ' completed in 74s.'),
                'log' => 'Demo: simulated, nothing ran.', 'metadata' => json_encode(['branch' => $environment->branch, 'commit_hash' => $hash]),
                'started_at' => $at, 'finished_at' => $finished, 'duration_seconds' => $finished ? 74 : null, 'created_at' => $at, 'updated_at' => $at,
            ]);
        }
    }

    /** @param  list<array{string, bool, bool}>  $domains */
    private function domains(Site $site, array $domains): void
    {
        foreach ($domains as [$domain, $primary, $verified]) {
            DB::table('site_domains')->insert([
                'site_id' => $site->id, 'domain' => $domain, 'is_primary' => $primary, 'verified' => $verified,
                'domain_status' => $verified ? 'verified' : 'pending', 'ssl_status' => $verified ? 'active' : 'pending',
                'last_checked_at' => $this->now, 'created_at' => $this->now, 'updated_at' => $this->now,
            ]);
        }
    }

    private function backups(Site $site, Environment $environment, User $user): void
    {
        $rows = [];
        foreach ([[9, 'automated', 'daily'], [33, 'automated', 'daily'], [48, 'pre_deploy', 'daily'], [57, 'automated', 'daily'], [24 * 8, 'automated', 'weekly'], [120, 'manual', 'daily']] as [$hoursAgo, $type, $tier]) {
            $at = $this->now->copy()->subHours($hoursAgo);
            $rows[] = [
                'site_id' => $site->id, 'environment_id' => $environment->id, 'created_by' => $type === 'manual' ? $user->id : null, 'type' => $type,
                'status' => 'complete', 'storage_disk' => 'local', 'db_path' => 'demo/' . $site->slug . '/db.sql.gz', 'files_path' => 'demo/' . $site->slug . '/files.tar.gz',
                'size_bytes' => (380 + $hoursAgo) * 1048576, 'retention_tier' => $tier, 'verified_at' => $at->copy()->addMinutes(3),
                'created_at' => $at, 'updated_at' => $at, 'expires_at' => $at->copy()->addDays($tier === 'weekly' ? 28 : 7),
            ];
        }
        DB::table('backups')->insert($rows);
    }

    /**
     * Ninety days of daily traffic counts and storage measurements. The month's usage record and the
     * snapshots' running totals are added up from the same daily rows, so every page that shows
     * traffic agrees. A site that was never live gets storage only: no day of traffic is invented.
     *
     * @param  list<int>  $missedDays  days ago on which the daily count did not run
     */
    private function usage(Site $site, int $monthlyVisitors, float $storageGb, array $missedDays = []): void
    {
        $live = $monthlyVisitors > 0;
        $db = (int) ($storageGb * 0.2 * 1024 ** 3);
        $files = (int) ($storageGb * 0.8 * 1024 ** 3);
        $base = intdiv($monthlyVisitors, 30);
        $monthStart = $this->now->copy()->startOfMonth()->startOfDay();

        $visitorRows = [];
        $snapshotRows = [];
        $month = ['visitors' => 0, 'page_views' => 0, 'bandwidth' => 0];
        for ($ago = 89; $ago >= 0; $ago--) {
            $date = $this->now->copy()->subDays($ago)->startOfDay();
            if ($date->isSameDay($date->copy()->startOfMonth())) {
                $month = ['visitors' => 0, 'page_views' => 0, 'bandwidth' => 0];
            }
            if ($live && ! in_array($ago, $missedDays, true)) {
                // Weekdays busier than weekends, with a gentle rise towards today.
                $visitors = (int) round($base * ($date->isWeekend() ? 0.7 : 1.1) * (0.85 + (89 - $ago) / 89 * 0.3) + ($ago * 7) % 13);
                $pageViews = (int) round($visitors * 2.6);
                $bandwidth = $pageViews * 1468006;
                $visitorRows[] = [
                    'site_id' => $site->id, 'date' => $date->toDateString(), 'unique_visitors' => $visitors, 'page_views' => $pageViews,
                    'requests' => $pageViews * 18, 'bandwidth_bytes' => $bandwidth, 'synced_at' => $date->copy()->addDay()->addHour(),
                    'created_at' => $this->now, 'updated_at' => $this->now,
                ];
                $month['visitors'] += $visitors;
                $month['page_views'] += $pageViews;
                $month['bandwidth'] += $bandwidth;
            }
            $snapshotRows[] = [
                'site_id' => $site->id, 'recorded_at' => $date->copy()->addHours(3), 'db_size_bytes' => max(0, $db - $ago * 262144),
                'files_size_bytes' => max(0, $files - $ago * 3 * 1048576), 'visits' => $month['page_views'], 'unique_visitors' => $live ? $month['visitors'] : null,
                'bandwidth_bytes' => $month['bandwidth'], 'cache_hit_ratio' => null, 'created_at' => $this->now, 'updated_at' => $this->now,
            ];
        }
        DB::table('site_visitor_days')->insert($visitorRows);
        DB::table('usage_snapshots')->insert($snapshotRows);

        DB::table('usage_records')->insert([
            'site_id' => $site->id, 'period' => $monthStart->format('Y-m'), 'visits' => $month['page_views'], 'unique_visitors' => $live ? $month['visitors'] : null,
            'db_size_bytes' => $db, 'files_size_bytes' => $files, 'bandwidth_bytes' => $month['bandwidth'], 'search_size_bytes' => 0,
            'visits_warning' => false, 'db_warning' => false, 'files_warning' => false, 'bandwidth_warning' => false, 'storage_warning' => false, 'over_limit' => false,
            'recorded_at' => $this->now, 'created_at' => $this->now, 'updated_at' => $this->now,
        ]);
    }

    private function variables(Site $site, Environment $production, Environment $develop, Environment $preview): void
    {
        $site->setEnvVarsAttribute(['SITE_NAME' => 'Kestrel Ceramics', 'STRIPE_PUBLISHABLE_KEY' => 'pk_test_demo_not_real', 'MAILCHIMP_API_KEY' => 'demo-not-a-real-key-us21']);
        $site->save();
        $production->setEnvVarsAttribute(['STRIPE_SECRET_KEY' => 'sk_test_demo_not_real', 'ANALYTICS_ID' => 'G-DEMO0001']);
        // Production is released by hand, so these two edits wait for the next release, as the Settings design shows.
        $production->setPendingEnvVarsAttribute(['STRIPE_SECRET_KEY' => 'sk_test_demo_rotated', 'ANALYTICS_ID' => 'G-DEMO0001', 'DRUSH_OPTIONS_URI' => 'https://kestrelceramics.example']);
        $production->save();
        $develop->setEnvVarsAttribute(['ANALYTICS_ID' => '', 'DRUPAL_DEBUG' => 'true', 'MAIL_REROUTE_TO' => 'test-inbox@kestrelceramics.example']);
        $develop->save();
        // Previews never get Production's secrets unless sharing is switched on, so this one sets its own test key.
        $preview->setEnvVarsAttribute(['STRIPE_SECRET_KEY' => 'sk_test_demo_preview', 'CHECKOUT_COPY_V2' => 'on']);
        $preview->save();
    }

    /** Lifna's own Drupal cron runs on Production every 15 minutes; these rows are what the jobs list reads its last run from. */
    private function lifnaCron(Site $site, Environment $production): void
    {
        foreach ([30, 15, 0] as $minutesAgo) {
            $at = $this->now->copy()->startOfHour()->addMinutes(intdiv($this->now->minute, 15) * 15 - $minutesAgo);
            DB::table('actions')->insert([
                'site_id' => $site->id, 'environment_id' => $production->id, 'user_id' => null, 'type' => 'cron', 'status' => 'success',
                'progress' => 100, 'message' => 'Cron ran for ' . $site->slug . '/' . $production->slug . '.', 'log' => 'Demo: simulated run.',
                'started_at' => $at, 'finished_at' => $at->copy()->addSeconds(6), 'duration_seconds' => 6, 'created_at' => $at, 'updated_at' => $at,
            ]);
        }
    }

    private function workers(Environment $environment, Environment $develop): void
    {
        $row = fn (Environment $env, array $values): array => $values + [
            'environment_id' => $env->id, 'queues' => null, 'command' => null, 'schedule' => null, 'time_limit' => 60, 'sleep' => 3, 'processes' => 1,
            'enabled' => true, 'last_run_at' => null, 'last_run_ok' => null, 'last_run_output' => null, 'created_at' => $this->now, 'updated_at' => $this->now,
        ];
        DB::table('environment_workers')->insert([
            $row($environment, ['name' => 'Drupal queues', 'type' => 'custom', 'command' => EnvironmentWorker::DRUPAL_QUEUES_COMMAND, 'processes' => 2]),
            $row($develop, ['name' => 'Drupal cron', 'type' => 'schedule', 'command' => 'drush cron', 'schedule' => '*/30 * * * *',
                'last_run_at' => $this->now->copy()->startOfHour()->addMinutes($this->now->minute >= 30 ? 30 : 0), 'last_run_ok' => true, 'last_run_output' => 'Demo: simulated run. Cron run completed.']),
            $row($develop, ['name' => 'Search index', 'type' => 'schedule', 'command' => 'drush search-api:index', 'schedule' => '0 */6 * * *',
                'last_run_at' => $this->now->copy()->startOfDay()->addHours(intdiv($this->now->hour, 6) * 6), 'last_run_ok' => false, 'last_run_output' => "Demo: simulated run.\n[error] Search server is not reachable."]),
            $row($develop, ['name' => 'Image derivatives', 'type' => 'custom', 'command' => 'drush kestrel:warm-image-styles', 'enabled' => false]),
        ]);
        DB::table('environment_workers')->insert([
            [
                'environment_id' => $environment->id, 'name' => 'Order emails', 'type' => 'queue', 'queues' => json_encode(['default']), 'command' => null, 'schedule' => null, 'timezone' => null,
                'time_limit' => 300, 'sleep' => 3, 'processes' => 1, 'enabled' => true, 'last_run_at' => null, 'last_run_ok' => null, 'last_run_output' => null,
                'created_at' => $this->now, 'updated_at' => $this->now,
            ],
            [
                'environment_id' => $environment->id, 'name' => 'Stock sync', 'type' => 'schedule', 'queues' => null, 'command' => 'drush kestrel:stock-sync', 'schedule' => '0 * * * *', 'timezone' => null,
                'time_limit' => 600, 'sleep' => 10, 'processes' => 1, 'enabled' => true, 'last_run_at' => $this->now->copy()->startOfHour(), 'last_run_ok' => false,
                'last_run_output' => self::STOCK_SYNC_FAILED, 'created_at' => $this->now, 'updated_at' => $this->now,
            ],
            [
                'environment_id' => $environment->id, 'name' => 'Nightly order export', 'type' => 'schedule', 'queues' => null, 'command' => 'drush kestrel:export-orders --since=yesterday',
                'schedule' => '0 2 * * *', 'timezone' => 'Europe/London', 'time_limit' => 0, 'sleep' => 0, 'processes' => 1, 'enabled' => false,
                'last_run_at' => $this->now->copy()->subDays(3)->setTime(2, 0), 'last_run_ok' => true, 'last_run_output' => 'Demo: simulated run. Exported 23 orders to orders-export.csv.',
                'created_at' => $this->now, 'updated_at' => $this->now,
            ],
        ]);
        $this->jobRuns($environment);
    }

    private const string STOCK_SYNC_FAILED = "Demo: simulated run.\n> drush kestrel:stock-sync\n [notice] Fetching stock levels from the supplier feed\n [notice] 212 products in the feed\n [error]  Supplier feed answered 503 Service Unavailable after 30 seconds.\n [error]  Stock sync stopped. No stock levels were changed.";

    // Hourly runs of Stock sync for the last half day, the newest failed, so a job's history and failed state show truthfully.
    private function jobRuns(Environment $environment): void
    {
        $workers = DB::table('environment_workers')->where('environment_id', $environment->id)->where('type', 'schedule')->pluck('id', 'name');
        $rows = [];
        $latest = $this->now->copy()->startOfHour();
        foreach (range(0, 11) as $hoursAgo) {
            $at = $latest->copy()->subHours($hoursAgo);
            $failed = $hoursAgo === 0;
            $updated = 9 + ($hoursAgo * 5) % 11;
            $rows[] = [
                'environment_worker_id' => $workers['Stock sync'], 'trigger' => $hoursAgo === 4 ? 'manual' : 'schedule', 'user_id' => null,
                'status' => $failed ? 'failed' : 'succeeded', 'started_at' => $at, 'finished_at' => $at->copy()->addSeconds($failed ? 31 : 6 + $hoursAgo % 4),
                'duration_seconds' => $failed ? 31 : 6 + $hoursAgo % 4,
                'output' => $failed ? self::STOCK_SYNC_FAILED : "Demo: simulated run.\n> drush kestrel:stock-sync\n [notice] Fetching stock levels from the supplier feed\n [notice] 212 products in the feed\n [success] {$updated} products updated.",
                'created_at' => $at, 'updated_at' => $at,
            ];
        }
        foreach ([3, 4, 5] as $daysAgo) {
            $at = $this->now->copy()->subDays($daysAgo)->setTime(2, 0);
            $rows[] = [
                'environment_worker_id' => $workers['Nightly order export'], 'trigger' => 'schedule', 'user_id' => null, 'status' => 'succeeded',
                'started_at' => $at, 'finished_at' => $at->copy()->addSeconds(14), 'duration_seconds' => 14,
                'output' => "Demo: simulated run.\n> drush kestrel:export-orders --since=yesterday\n [success] Exported " . (18 + $daysAgo) . ' orders to orders-export.csv.',
                'created_at' => $at, 'updated_at' => $at,
            ];
        }
        DB::table('environment_worker_runs')->insert($rows);
    }

    // Nightly scans for the other live sites: one clean, one that failed, so Security shows each state truthfully.
    private function scan(Site $site, string $status, int $hoursAgo): void
    {
        $at = $this->now->copy()->subHours($hoursAgo);
        DB::table('security_audits')->insert([
            'site_id' => $site->id, 'commit_sha' => substr(hash('sha1', $site->slug), 0, 40), 'status' => $status,
            'result' => $status === 'secure' ? json_encode(['advisories' => []]) : null,
            'failure' => $status === 'failed' ? 'composer audit could not reach packages.drupal.org (timed out after 120 seconds).' : null,
            'started_at' => $at, 'completed_at' => $at->copy()->addMinutes(2), 'created_at' => $at, 'updated_at' => $at,
        ]);
    }

    private function security(Site $site): void
    {
        $auditAt = $this->now->copy()->subHours(6);
        $auditId = DB::table('security_audits')->insertGetId([
            'site_id' => $site->id, 'commit_sha' => str_repeat('9f3c', 10), 'status' => 'findings_detected',
            'result' => json_encode(['advisories' => []]), 'started_at' => $auditAt, 'completed_at' => $auditAt, 'created_at' => $auditAt, 'updated_at' => $auditAt,
        ]);
        $finding = fn (string $package, string $title, string $severity, string $installed, ?string $fixed, string $id, string $status = 'actionable'): int => DB::table('security_findings')->insertGetId([
            'site_id' => $site->id, 'security_audit_id' => $auditId, 'package' => $package, 'ecosystem' => 'composer', 'advisory_id' => $id,
            'title' => $title, 'severity' => $severity, 'installed_version' => $installed, 'fixed_version' => $fixed, 'status' => $status,
            'detected_at' => $auditAt, 'created_at' => $auditAt, 'updated_at' => $auditAt,
        ]);
        $webform = $finding('drupal/webform', 'Access bypass in submission exports', 'high', '6.3.0', '6.3.2', 'DEMO-SA-CONTRIB-118');
        $core = $finding('drupal/core', 'Cross-site scripting in the toolbar', 'medium', '11.2.4', '11.2.5', 'DEMO-SA-CORE-007');
        $finding('npm-asset/swiper', 'Prototype pollution', 'low', '11.1.1', null, 'DEMO-GHSA-0001');
        $metatag = $finding('drupal/metatag', 'Information disclosure', 'medium', '2.1.0', '2.1.1', 'DEMO-SA-CONTRIB-090', 'resolved');

        $update = $this->environment($site, 'update-webform-632', 'update', 'lifna/security-webform-632');
        $review = $this->pilotTask($site, $auditId, $webform, 'ready_for_review', 6, [
            'branch' => 'lifna/security-webform-632', 'environment_id' => $update->id, 'pull_request_number' => 43,
            'pull_request_url' => 'https://github.com/meridian-studio/kestrel-ceramics/pull/43', 'ci_status' => 'success',
        ]);
        $running = $this->pilotTask($site, $auditId, $core, 'update_applied', 0, ['branch' => 'lifna/security-core-1125']);
        $merged = $this->pilotTask($site, $auditId, $metatag, 'resolved', 24 * 9, ['branch' => 'lifna/security-metatag-211', 'pull_request_number' => 39]);

        $event = fn (?int $taskId, string $type, ?string $status, string $message, int $minutesAgo): bool => DB::table('pilot_events')->insert([
            'site_id' => $site->id, 'pilot_task_id' => $taskId, 'type' => $type, 'status' => $status, 'message' => $message,
            'created_at' => $this->now->copy()->subMinutes($minutesAgo), 'updated_at' => $this->now->copy()->subMinutes($minutesAgo),
        ]);
        $event($merged, 'task_state_changed', 'resolved', 'Update run merged: drupal/metatag 2.1.0 to 2.1.1.', 60 * 24 * 9);
        $event(null, 'audit_completed', 'findings_detected', 'Nightly audit found 3 advisories.', 60 * 6);
        foreach ([['planning', 358], ['branch_created', 356], ['update_applied', 350], ['testing', 330], ['ci_pending', 320], ['ready_for_review', 300]] as [$state, $ago]) {
            $event($review, 'task_state_changed', $state, 'drupal/webform: ' . str_replace('_', ' ', $state) . '.', $ago);
        }
        foreach ([['planning', 6], ['branch_created', 5], ['update_applied', 4]] as [$state, $ago]) {
            $event($running, 'task_state_changed', $state, 'drupal/core: ' . str_replace('_', ' ', $state) . '.', $ago);
        }
    }

    /** @param  array<string, mixed>  $extra */
    private function pilotTask(Site $site, int $auditId, int $findingId, string $state, int $hoursAgo, array $extra = []): int
    {
        $id = DB::table('pilot_tasks')->insertGetId($extra + [
            'site_id' => $site->id, 'type' => 'security_update', 'security_finding_id' => $findingId, 'state' => $state, 'provider' => 'github',
            'repository' => 'meridian-studio/' . $site->slug, 'security_audit_id' => $auditId, 'repair_attempts' => 0,
            'created_at' => $this->now->copy()->subHours($hoursAgo), 'updated_at' => $this->now->copy()->subHours($hoursAgo),
        ]);
        DB::table('pilot_task_findings')->insert(['pilot_task_id' => $id, 'security_finding_id' => $findingId]);

        return $id;
    }

    private function monitoring(Environment $environment, bool $withErrors): void
    {
        for ($i = 23; $i >= 0; $i--) {
            $hour = $this->now->copy()->startOfHour()->subHours($i);
            $requests = 600 + (int) round(sin($i / 4) * 320) + ($i % 5) * 40;
            $histogram = array_fill(0, count(PerformanceService::BUCKETS_MS) + 1, 0);
            $slow = $i % 6 === 2 ? 0.06 : 0.0;
            foreach ([1 => 0.22, 2 => 0.38 - $slow, 3 => 0.2, 4 => 0.12, 5 => 0.05, 6 => 0.02 + $slow / 2, 8 => 0.01 + $slow / 2] as $bucket => $share) {
                $histogram[$bucket] = (int) round($requests * $share);
            }
            PerformanceHour::create([
                'environment_id' => $environment->id, 'hour' => $hour, 'requests' => $requests, 'total_ms' => $requests * (190 + $i % 7 * 12),
                'max_ms' => 1400 + $i * 13, 'server_errors' => $withErrors && $i === 3 ? 2 : 0, 'client_errors' => 8 + $i % 4,
                'max_memory_kb' => 96 * 1024, 'histogram' => $histogram,
            ]);
            foreach ([['GET', '/', 0.34, 120], ['GET', '/shop', 0.22, 210], ['GET', '/product/{id}', 0.18, 260], ['POST', '/cart/add', 0.04, 640], ['GET', '/checkout', 0.03, 910]] as [$method, $path, $share, $ms]) {
                $count = max(1, (int) round($requests * $share));
                PerformanceRoute::create([
                    'environment_id' => $environment->id, 'hour' => $hour, 'method' => $method, 'path' => $path,
                    'requests' => $count, 'total_ms' => $count * $ms, 'max_ms' => $ms * 3, 'server_errors' => 0,
                ]);
            }
        }

        if (! $withErrors) {
            return;
        }

        foreach ([
            ['Error', 'Call to a member function label() on null', 'modules/custom/wishlist/src/WishlistBlock.php', 48, 3, 20, 12],
            [\GuzzleHttp\Exception\ConnectException::class, 'cURL error 28: Operation timed out', 'modules/contrib/commerce_stripe/src/Plugin/Commerce/PaymentGateway/Stripe.php', 211, 14, 60 * 24 * 6, 60 * 20],
        ] as [$type, $message, $file, $line, $times, $firstAgo, $lastAgo]) {
            $issue = ErrorIssue::create([
                'environment_id' => $environment->id, 'fingerprint' => hash('sha256', $environment->id . $message), 'type' => $type, 'message' => $message,
                'file' => $file, 'line' => $line, 'status' => ErrorIssue::STATUS_OPEN, 'occurrences' => $times, 'latest_event' => [],
                'first_seen_at' => $this->now->copy()->subMinutes($firstAgo), 'last_seen_at' => $this->now->copy()->subMinutes($lastAgo),
            ]);
            // One event per occurrence, spread evenly, so the hourly error chart adds up to the times each error was seen.
            for ($i = 0; $i < $times; $i++) {
                $minutesAgo = $lastAgo + intdiv(($firstAgo - $lastAgo) * $i, max(1, $times - 1));
                DB::table('error_events')->insert(['error_issue_id' => $issue->id, 'created_at' => $this->now->copy()->subMinutes($minutesAgo)]);
            }
        }
    }

    private function activity(Site $site, Environment $environment, User $owner, User $developer): void
    {
        foreach ([
            [$owner, 'backup', 'Manual backup of Production', 60 * 120],
            [$developer, 'env_var_change', 'Changed ANALYTICS_ID on develop', 60 * 30],
            [$developer, 'cache_clear', 'Cleared the Drupal cache on Production', 60 * 4],
        ] as [$user, $type, $message, $minutesAgo]) {
            $at = $this->now->copy()->subMinutes($minutesAgo);
            DB::table('actions')->insert([
                'site_id' => $site->id, 'environment_id' => $environment->id, 'user_id' => $user->id, 'type' => $type, 'status' => 'success',
                'progress' => 100, 'message' => $message, 'log' => 'Demo: simulated.', 'started_at' => $at, 'finished_at' => $at->copy()->addSeconds(40),
                'duration_seconds' => 40, 'created_at' => $at, 'updated_at' => $at,
            ]);
        }
    }

    /** DDEV projects in every state the page can show. Their tokens are thrown away, so none of them works. */
    private function localProjects(Site $site, Environment $production, Environment $develop, User $owner, User $developer): void
    {
        $tokens = app(LocalAccessTokenService::class);
        $issue = fn (User $user, Environment $environment, string $name, int $days, array $abilities = []): LocalAccessToken => $tokens
            ->issue($user, $site, $environment, $name, $tokens->projectAbilities($abilities), $this->now->copy()->addDays($days))[0];

        $laptop = $issue($owner, $develop, 'Studio laptop', 62, ['push']);
        $laptop->forceFill(['created_at' => $this->now->copy()->subDays(28), 'verified_at' => $this->now->copy()->subHours(3), 'last_used_at' => $this->now->copy()->subHours(3)])->save();
        foreach (['data_pull' => 3, 'data_push' => 50] as $type => $hoursAgo) {
            Action::create([
                'site_id' => $site->id, 'environment_id' => $develop->id, 'user_id' => $owner->id, 'type' => $type, 'status' => 'success', 'progress' => 100,
                'message' => $type === 'data_pull' ? 'Database and files pulled' : 'Database and files replaced', 'metadata' => ['local_access_token_id' => $laptop->id],
                'started_at' => $this->now->copy()->subHours($hoursAgo), 'finished_at' => $this->now->copy()->subHours($hoursAgo),
            ])->forceFill(['created_at' => $this->now->copy()->subHours($hoursAgo)])->save();
        }
        $issue($developer, $develop, 'Developer workstation', 80)->forceFill(['verified_at' => $this->now->copy()->subDay(), 'last_used_at' => $this->now->copy()->subDay()])->save();
        $issue($owner, $develop, 'Old iMac', 90)->forceFill(['created_at' => $this->now->copy()->subDays(95), 'expires_at' => $this->now->copy()->subDays(5)])->save();
        $issue($owner, $production, 'Studio laptop', 89);
    }

    private function agency(User $owner, User $client): void
    {
        $agency = Agency::create([
            'owner_id' => $owner->id, 'name' => 'Lantern Digital', 'slug' => 'lantern-digital', 'email' => $owner->email, 'country' => 'GB',
            'payout_balance' => 0, 'discount_status' => 'none', 'discount_percent' => 0, 'active' => true,
        ]);
        DB::table('agency_memberships')->insert(['agency_id' => $agency->id, 'user_id' => $owner->id, 'role' => 'owner', 'joined_at' => $this->now, 'created_at' => $this->now, 'updated_at' => $this->now]);

        $site = $this->site([
            'user_id' => $client->id, 'agency_id' => $agency->id, 'name' => 'Upland Rambles', 'slug' => 'upland-rambles', 'billing_status' => 'active',
            'billing_started_at' => $this->now->copy()->subDays(60), 'git_remote_url' => 'https://github.com/lantern-digital/upland-rambles.git',
        ]);
        $main = $this->environment($site, 'main', 'production', 'main');
        $this->deployment($site, $main, $owner, 'success', 'Trail map embeds', 60 * 30);
        $this->backups($site, $main, $owner);
        $this->usage($site, 2300, 0.7);
        $this->scan($site, 'secure', 7);
    }

    private function support(User $owner, User $support): void
    {
        $at = $this->now->copy()->subDays(2);
        $ticketId = DB::table('support_tickets')->insertGetId([
            'user_id' => $owner->id, 'site_id' => Site::where('slug', 'kestrel-ceramics')->value('id'), 'reference' => 'LIF-DEMO-1001',
            'subject' => 'Wishlist deploy fails on develop', 'message' => 'The develop deploy fails at config import. Can you take a look?',
            'type' => 'deploy_issue', 'status' => 'waiting_user', 'priority' => 'normal', 'assigned_to' => $support->id, 'created_at' => $at, 'updated_at' => $at,
        ]);
        DB::table('support_ticket_replies')->insert([
            'support_ticket_id' => $ticketId, 'user_id' => $support->id, 'is_staff' => true, 'created_at' => $at->copy()->addHours(2), 'updated_at' => $at->copy()->addHours(2),
            'message' => 'The view config needs the commerce_wishlist module. Add it to composer.json and deploy again.',
        ]);
        $opened = $this->now->copy()->subHours(5);
        DB::table('support_tickets')->insert([
            'user_id' => $owner->id, 'site_id' => Site::where('slug', 'fernhill-dental')->value('id'), 'reference' => 'LIF-DEMO-1002',
            'subject' => 'Booking form emails are not arriving', 'message' => 'Patients say they get no confirmation email after booking since this morning.',
            'type' => 'general', 'status' => 'open', 'priority' => 'high', 'created_at' => $opened, 'updated_at' => $opened,
        ]);
    }

    private function interest(): void
    {
        foreach ([['Rowan Hale', 'rowan', 'Hale Studio', 'agency', 'We look after 30 Drupal sites.'], ['Mina Clarke', 'mina', null, 'customer', 'Moving a charity site off shared hosting.']] as [$name, $local, $company, $type, $message]) {
            DB::table('interest_registrations')->insert([
                'name' => $name, 'email' => DemoMode::email($local), 'company' => $company, 'account_type' => $type, 'message' => $message,
                'created_at' => $this->now->copy()->subDays(3), 'updated_at' => $this->now->copy()->subDays(3),
            ]);
        }
    }
}
