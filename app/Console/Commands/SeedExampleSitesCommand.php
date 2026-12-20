<?php

namespace App\Console\Commands;

use App\Models\Environment;
use App\Models\ErrorIssue;
use App\Models\PerformanceHour;
use App\Models\PerformanceRoute;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Services\EmailSignupService;
use App\Services\PerformanceService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SeedExampleSitesCommand extends Command
{
    private const array SLUGS = ['example-pinfold-pottery', 'example-northgate-dental', 'example-portfolio'];

    private const string SERVER_SLUG = 'example-northgate-01';

    protected $signature = 'lifna:seed-examples {email : Email address of the account that will own the example sites}
        {--create : Create a customer account with that address first, if none exists, and print a one-time password}';

    protected $description = 'Add example sites and a server to a preview install, for looking around. Refuses on an install that has real sites';

    public function handle(EmailSignupService $signup): int
    {
        $email = strtolower(trim((string) $this->argument('email')));
        $user = User::where('email', $email)->first();

        if (! $user instanceof User && $this->option('create')) {
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $this->error("{$email} is not an email address.");

                return self::FAILURE;
            }

            $password = Str::password(24);
            $user = $signup->createAccount('Example Customer', $email, $password);
            $this->info("Created a customer account for {$user->email}.");
            // Shown once and stored only as a hash.
            $this->line("Password: {$password}");
        }

        if (! $user instanceof User) {
            $this->error("No account uses {$email}. Sign up with that address first, or run this again with --create.");

            return self::FAILURE;
        }

        // The records below have no containers behind them, so they must never sit next to real customer sites.
        $realSites = Site::withTrashed()->whereNotIn('slug', self::SLUGS)->count();
        $realServers = Server::query()->where('slug', '!=', self::SERVER_SLUG)->where('provider', '!=', 'local')->count();
        if ($realSites > 0 || $realServers > 0) {
            $this->error("This install already has {$realSites} site(s) and {$realServers} server(s) of its own. Example data is only for an empty preview install.");

            return self::FAILURE;
        }

        if (Site::withTrashed()->whereIn('slug', self::SLUGS)->exists()) {
            $this->info('The example sites are already here.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($user): void {
            $now = now();
            $server = $this->server($user, $now);

            $pinfold = $this->site($user, $now, [
                'name' => 'Pinfold Pottery', 'slug' => self::SLUGS[0], 'hosting' => 'shared', 'billing_status' => 'active',
                'billing_started_at' => $now->copy()->subDays(40), 'drupal_version' => '11.2.4', 'redis_enabled' => true, 'pilot_security_updates_enabled' => true,
                'git_remote_url' => 'https://github.com/example/pinfold-pottery.git',
                'last_deploy_at' => $now->copy()->subHours(5), 'last_backup_at' => $now->copy()->subHours(9),
            ]);
            $main = $this->environment($pinfold, $now, 'main', 'production', 'main');
            $develop = $this->environment($pinfold, $now, 'develop', 'development', 'develop');
            $preview = $this->environment($pinfold, $now, 'pr-42-checkout-copy', 'preview', 'feature/checkout-copy');
            $this->deployment($pinfold, $main, $user, $now, 'success', 'Update opening hours block', '9f3c2a1b7d1e4f60a2b3c4d5e6f708192a3b4c5d', 300, 'manual');
            $this->deployment($pinfold, $main, $user, $now, 'success', 'Bump drupal/core to 11.2.4', '4be81d07c0aa4f60a2b3c4d5e6f708192a3b4c5d', 2900, 'manual');
            $this->deployment($pinfold, $develop, $user, $now, 'success', 'Add wishlist to product page', 'c7d2e9aa10aa4f60a2b3c4d5e6f708192a3b4c5d', 95, 'webhook');
            $this->deployment($pinfold, $develop, $user, $now, 'failed', 'Wishlist view config', 'aa01b2c3d4aa4f60a2b3c4d5e6f708192a3b4c5d', 160, 'webhook');
            $this->deployment($pinfold, $preview, $user, $now, 'success', 'Rewrite checkout help text', 'e1f2a3b4c5aa4f60a2b3c4d5e6f708192a3b4c5d', 55, 'webhook');
            $this->domains($pinfold, $now);
            $this->backups($pinfold, $main, $user, $now);
            $this->usage($pinfold, $now);
            $this->security($pinfold, $now);
            $this->monitoring($main, $now);

            $northgate = $this->site($user, $now, [
                'name' => 'Northgate Dental', 'slug' => self::SLUGS[1], 'hosting' => 'dedicated', 'server_id' => $server->id,
                'billing_status' => 'server', 'drupal_version' => '10.5.2',
                'git_remote_url' => 'https://github.com/example/northgate-dental.git', 'last_deploy_at' => $now->copy()->subDay(),
            ]);
            $northMain = $this->environment($northgate, $now, 'main', 'production', 'main', ['server_id' => $server->id]);
            $northDevelop = $this->environment($northgate, $now, 'develop', 'development', 'develop', ['server_id' => $server->id]);
            $this->deployment($northgate, $northMain, $user, $now, 'success', 'Appointment form validation', '77aa1d07c0aa4f60a2b3c4d5e6f708192a3b4c5d', 1500, 'manual');
            $this->deployment($northgate, $northDevelop, $user, $now, 'success', 'New team page layout', '88bb1d07c0aa4f60a2b3c4d5e6f708192a3b4c5d', 240, 'webhook');

            $portfolio = $this->site($user, $now, [
                'name' => 'Example Portfolio', 'slug' => self::SLUGS[2], 'hosting' => 'shared', 'billing_status' => 'free',
                'trial_ends_at' => $now->copy()->addDays(12), 'drupal_version' => '11.2.4',
                'git_remote_url' => 'https://github.com/example/portfolio.git',
            ]);
            $portfolioMain = $this->environment($portfolio, $now, 'main', 'production', 'main', ['health_ok' => false, 'health_message' => 'HTTP 500 from /']);
            $this->deployment($portfolio, $portfolioMain, $user, $now, 'failed', 'Initial import', '1a2b3c4d5eaa4f60a2b3c4d5e6f708192a3b4c5d', 35, 'manual');
        });

        $this->info("Added three example sites and one example server for {$user->email}.");
        $this->line('They are records only. Nothing runs behind them, so deploys, backups and restores on them will not complete.');

        return self::SUCCESS;
    }

    private function server(User $user, Carbon $now): Server
    {
        $server = new Server;
        $server->forceFill([
            'name' => 'northgate-01', 'slug' => self::SERVER_SLUG, 'pool' => 'dedicated', 'provider' => 'manual', 'status' => 'active',
            'user_id' => $user->id, 'public_ipv4' => '203.0.113.24', 'last_heartbeat_at' => $now, 'pod_version' => 'example',
            'reboot_required' => true,
            'capacity' => ['cpu_cores' => 8, 'memory_bytes' => 16 * 1024 ** 3, 'memory_used_bytes' => 10 * 1024 ** 3, 'disk_bytes' => 160 * 1024 ** 3, 'disk_used_bytes' => 69 * 1024 ** 3],
        ])->save();

        for ($i = 96; $i >= 0; $i--) {
            DB::table('server_usage_samples')->insert([
                'server_id' => $server->id, 'recorded_at' => $now->copy()->subMinutes($i * 15), 'cpu_cores' => 8,
                'load_1m' => round(1.2 + sin($i / 6) * 0.8, 2), 'cpu_percent' => round(22 + sin($i / 6) * 14, 1),
                'memory_percent' => round(61 + cos($i / 9) * 6, 1), 'disk_percent' => 43,
            ]);
        }

        return $server;
    }

    /** @param  array<string, mixed>  $attributes */
    private function site(User $user, Carbon $now, array $attributes): Site
    {
        $site = new Site;
        $site->forceFill($attributes + [
            'user_id' => $user->id, 'type' => 'github', 'git_provider' => 'github', 'git_default_branch' => 'main',
            'git_develop_branch' => 'develop', 'status' => 'active', 'php_version' => config()->string('lifna.default_php_version'),
            'auto_security_updates' => true, 'created_at' => $now->copy()->subDays(60),
        ])->save();

        return $site;
    }

    /** @param  array<string, mixed>  $extra */
    private function environment(Site $site, Carbon $now, string $slug, string $type, string $branch, array $extra = []): Environment
    {
        $prefix = ['production' => '', 'development' => 'develop.', 'preview' => $slug . '.', 'update' => $slug . '.'][$type] ?? '';
        $environment = new Environment;
        $environment->forceFill($extra + [
            'site_id' => $site->id, 'name' => $slug, 'slug' => $slug, 'type' => $type, 'branch' => $branch, 'status' => 'active',
            'is_primary' => $type === 'production', 'url' => 'https://' . $prefix . $site->slug . '.' . $site->siteDomain(),
            'health_ok' => true, 'last_health_check_at' => $now->copy()->subMinutes(2), 'php_version' => $site->php_version,
            'deploy_mode' => $type === 'production' ? 'manual' : 'auto', 'drupal_installed_at' => $now->copy()->subDays(50),
            'last_deploy_at' => $now->copy()->subHours(5),
        ])->save();

        return $environment;
    }

    private function deployment(Site $site, Environment $environment, User $user, Carbon $now, string $status, string $message, string $hash, int $minutesAgo, string $trigger): void
    {
        $at = $now->copy()->subMinutes($minutesAgo);
        $last = $status === 'failed'
            ? 'Error: Configuration import failed: views.view.products depends on missing module commerce_wishlist'
            : 'Health check passed';

        DB::table('deployments')->insert([
            'site_id' => $site->id, 'environment_id' => $environment->id, 'triggered_by' => $user->id, 'branch' => $environment->branch,
            'commit_hash' => $hash, 'commit_message' => $message, 'status' => $status, 'trigger' => $trigger,
            'log' => "Example log. Nothing ran.\ncomposer install\ndrush updb -y\ndrush cim -y\ndrush cr\n{$last}\n",
            'started_at' => $at, 'finished_at' => $at->copy()->addSeconds(74), 'duration_seconds' => 74, 'created_at' => $at, 'updated_at' => $at,
        ]);
    }

    private function domains(Site $site, Carbon $now): void
    {
        foreach ([['pinfold-pottery.example', true, 'verified', 'active'], ['www.pinfold-pottery.example', false, 'pending', 'pending']] as [$domain, $primary, $dns, $ssl]) {
            DB::table('site_domains')->insert([
                'site_id' => $site->id, 'domain' => $domain, 'is_primary' => $primary, 'verified' => $primary, 'domain_status' => $dns,
                'ssl_status' => $ssl, 'last_checked_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    private function backups(Site $site, Environment $environment, User $user, Carbon $now): void
    {
        foreach ([[9, 'automated'], [33, 'automated'], [48, 'pre_deploy'], [57, 'automated'], [120, 'manual']] as [$hoursAgo, $type]) {
            $at = $now->copy()->subHours($hoursAgo);
            DB::table('backups')->insert([
                'site_id' => $site->id, 'environment_id' => $environment->id, 'created_by' => $user->id, 'type' => $type, 'status' => 'complete',
                'storage_disk' => 'local', 'db_path' => 'example/db.sql.gz', 'files_path' => 'example/files.tar.gz',
                'size_bytes' => (380 + $hoursAgo) * 1048576, 'created_at' => $at, 'updated_at' => $at, 'expires_at' => $now->copy()->addDays(30),
            ]);
        }
    }

    private function security(Site $site, Carbon $now): void
    {
        $auditAt = $now->copy()->subHours(6);
        $auditId = DB::table('security_audits')->insertGetId([
            'site_id' => $site->id, 'commit_sha' => '9f3c2a1b7d1e4f60a2b3c4d5e6f708192a3b4c5d', 'status' => 'findings_detected',
            'result' => json_encode(['advisories' => []]), 'started_at' => $auditAt, 'completed_at' => $auditAt, 'created_at' => $auditAt, 'updated_at' => $auditAt,
        ]);
        $finding = fn (string $package, string $title, string $severity, string $installed, ?string $fixed, string $id): int => DB::table('security_findings')->insertGetId([
            'site_id' => $site->id, 'security_audit_id' => $auditId, 'package' => $package, 'ecosystem' => 'composer', 'advisory_id' => $id,
            'title' => $title, 'severity' => $severity, 'installed_version' => $installed, 'fixed_version' => $fixed, 'status' => 'actionable',
            'detected_at' => $auditAt, 'created_at' => $auditAt, 'updated_at' => $auditAt,
        ]);
        $webform = $finding('drupal/webform', 'Access bypass in submission exports', 'high', '6.3.0', '6.3.2', 'SA-CONTRIB-2026-118');
        $core = $finding('drupal/core', 'Cross-site scripting in the toolbar', 'medium', '11.2.4', '11.2.5', 'SA-CORE-2026-007');
        $finding('npm-asset/swiper', 'Prototype pollution', 'low', '11.1.1', null, 'GHSA-example');

        $update = $this->environment($site, $now, 'update-webform-632', 'update', 'lifna/security-webform-632');
        $review = $this->pilotTask($site, $now, $auditId, $webform, 'ready_for_review', 6, [
            'branch' => 'lifna/security-webform-632', 'environment_id' => $update->id, 'pull_request_number' => 43,
            'pull_request_url' => 'https://github.com/example/pinfold-pottery/pull/43', 'ci_status' => 'success',
        ]);
        $running = $this->pilotTask($site, $now, $auditId, $core, 'update_applied', 0, ['branch' => 'lifna/security-core-1125']);
        $oldFinding = $finding('drupal/metatag', 'Information disclosure', 'medium', '2.1.0', '2.1.1', 'SA-CONTRIB-2026-090');
        DB::table('security_findings')->where('id', $oldFinding)->update(['status' => 'resolved']);
        $merged = $this->pilotTask($site, $now, $auditId, $oldFinding, 'resolved', 24 * 9, ['branch' => 'lifna/security-metatag-211', 'pull_request_number' => 39, 'pull_request_url' => 'https://github.com/example/pinfold-pottery/pull/39']);

        $event = fn (?int $taskId, string $type, ?string $status, string $message, int $minutesAgo): bool => DB::table('pilot_events')->insert([
            'site_id' => $site->id, 'pilot_task_id' => $taskId, 'type' => $type, 'status' => $status, 'message' => $message,
            'created_at' => $now->copy()->subMinutes($minutesAgo), 'updated_at' => $now->copy()->subMinutes($minutesAgo),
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
    private function pilotTask(Site $site, Carbon $now, int $auditId, int $findingId, string $state, int $hoursAgo, array $extra = []): int
    {
        $id = DB::table('pilot_tasks')->insertGetId($extra + [
            'site_id' => $site->id, 'type' => 'security_update', 'security_finding_id' => $findingId, 'state' => $state, 'provider' => 'github',
            'repository' => 'example/pinfold-pottery', 'security_audit_id' => $auditId, 'repair_attempts' => 0,
            'created_at' => $now->copy()->subHours($hoursAgo), 'updated_at' => $now->copy()->subHours($hoursAgo),
        ]);
        DB::table('pilot_task_findings')->insert(['pilot_task_id' => $id, 'security_finding_id' => $findingId]);

        return $id;
    }

    private function monitoring(Environment $environment, Carbon $now): void
    {
        for ($i = 23; $i >= 0; $i--) {
            $hour = $now->copy()->startOfHour()->subHours($i);
            $requests = 600 + (int) round(sin($i / 4) * 320) + ($i % 5) * 40;
            $histogram = array_fill(0, count(PerformanceService::BUCKETS_MS) + 1, 0);
            $slow = $i % 6 === 2 ? 0.06 : 0.0;
            foreach ([1 => 0.22, 2 => 0.38 - $slow, 3 => 0.2, 4 => 0.12, 5 => 0.05, 6 => 0.02 + $slow / 2, 8 => 0.01 + $slow / 2] as $bucket => $share) {
                $histogram[$bucket] = (int) round($requests * $share);
            }
            PerformanceHour::create([
                'environment_id' => $environment->id, 'hour' => $hour, 'requests' => $requests, 'total_ms' => $requests * (190 + $i % 7 * 12),
                'max_ms' => 1400 + $i * 13, 'server_errors' => $i === 3 ? 2 : ($i === 11 ? 1 : 0), 'client_errors' => 8 + $i % 4,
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

        foreach ([
            ['Error', 'Call to a member function label() on null', 'modules/custom/wishlist/src/WishlistBlock.php', 48, 3, 20, 12],
            [\GuzzleHttp\Exception\ConnectException::class, 'cURL error 28: Operation timed out', 'modules/contrib/commerce_stripe/src/Plugin/Commerce/PaymentGateway/Stripe.php', 211, 14, 60 * 24 * 6, 60 * 20],
        ] as [$type, $message, $file, $line, $times, $firstAgo, $lastAgo]) {
            ErrorIssue::create([
                'environment_id' => $environment->id, 'fingerprint' => hash('sha256', $message), 'type' => $type, 'message' => $message,
                'file' => $file, 'line' => $line, 'status' => ErrorIssue::STATUS_OPEN, 'occurrences' => $times, 'latest_event' => [],
                'first_seen_at' => $now->copy()->subMinutes($firstAgo), 'last_seen_at' => $now->copy()->subMinutes($lastAgo),
            ]);
        }
    }

    private function usage(Site $site, Carbon $now): void
    {
        for ($day = 29; $day >= 0; $day--) {
            DB::table('usage_snapshots')->insert([
                'site_id' => $site->id, 'recorded_at' => $now->copy()->subDays($day), 'db_size_bytes' => (210 + $day % 5) * 1048576,
                'files_size_bytes' => (1320 - $day * 6) * 1048576, 'visits' => 4200 + ($day % 7) * 600, 'unique_visitors' => 2100 + ($day % 7) * 300,
                'bandwidth_bytes' => (9 + $day % 4) * 1073741824, 'cache_hit_ratio' => 0.86, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }
}
