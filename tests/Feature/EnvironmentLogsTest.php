<?php

use App\Models\Deployment;
use App\Models\Environment;
use App\Models\EnvironmentWorker;
use App\Models\Site;
use App\Models\User;
use App\Services\MockSiteProvisioningService;
use App\Services\SiteProvisioningService;

function logsEnvironment(): array
{
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['slug' => 'jane']);
    $env = Environment::factory()->for($site)->create([
        'name' => 'main',
        'slug' => 'main',
        'type' => 'production',
        'status' => 'active',
        'server_path' => 'runtime-main-data',
    ]);

    return [$user, $site, $env];
}

function fakeLogReader(callable $respond): MockSiteProvisioningService
{
    $provisioner = new class($respond) extends MockSiteProvisioningService
    {
        /** @var list<list<string>> */
        public array $commands = [];

        public function __construct(private $respond) {}

        public function runUsageCommand(Environment $env, array $argv): array
        {
            $this->commands[] = $argv;

            return ($this->respond)($argv);
        }
    };
    app()->instance(SiteProvisioningService::class, $provisioner);

    return $provisioner;
}

test('the logs page offers every log and keeps Drupal as the default', function (): void {
    [$user, $site, $env] = logsEnvironment();

    $this->actingAs($user)
        ->get(route('environments.drupal-logs', [$site->slug, $env->slug]))
        ->assertOk()
        ->assertSee('data-log-sources', false)
        ->assertSeeInOrder(['Drupal', 'Access', 'Error', 'Cron', 'Deploy'])
        ->assertSee('href="' . route('environments.drupal-logs', [$site->slug, $env->slug, 'log' => 'access']) . '"', false)
        ->assertSee('data-log-pending', false);
});

test('the access log is read from the container and redacted', function (): void {
    [$user, $site, $env] = logsEnvironment();
    $provisioner = fakeLogReader(fn (): array => [
        'success' => true,
        'output' => '1.2.3.4 - - [19/Dec/2026:07:20:53 +0000] "GET /node/1?token=hunter2 HTTP/1.1" 200 149 "-" "curl/8.5.0"',
        'exit_code' => 0,
    ]);

    $this->actingAs($user)
        ->get(route('environments.drupal-logs', [$site->slug, $env->slug, 'log' => 'access', 'lines' => 500, 'fragment' => 1]))
        ->assertOk()
        ->assertSee('/var/log/lifna/access.log')
        ->assertSee('Last 500 lines')
        ->assertSee('GET /node/1?token=[REDACTED:url_secret]')
        ->assertDontSee('hunter2');

    expect($provisioner->commands)->toBe([['tail', '-n', '500', '/var/log/lifna/access.log']]);
});

test('an unknown line count falls back to the smallest choice', function (): void {
    [$user, $site, $env] = logsEnvironment();
    $provisioner = fakeLogReader(fn (): array => ['success' => true, 'output' => '', 'exit_code' => 0]);

    $this->actingAs($user)
        ->get(route('environments.drupal-logs', [$site->slug, $env->slug, 'log' => 'error', 'lines' => 999999, 'fragment' => 1]))
        ->assertOk()
        ->assertSee('/var/log/lifna/error.log')
        ->assertSee('Nothing logged yet');

    expect($provisioner->commands)->toBe([['tail', '-n', '100', '/var/log/lifna/error.log']]);
});

test('containers on an older runner say the server logs are not recording yet', function (): void {
    [$user, $site, $env] = logsEnvironment();
    fakeLogReader(fn (): array => [
        'success' => false,
        'output' => "tail: cannot open '/var/log/lifna/error.log' for reading: No such file or directory",
        'exit_code' => 1,
    ]);

    $this->actingAs($user)
        ->get(route('environments.drupal-logs', [$site->slug, $env->slug, 'log' => 'error', 'fragment' => 1]))
        ->assertOk()
        ->assertSee('Not recording yet')
        ->assertDontSee('Could not read the error log');
});

test('a failed read shows the error', function (): void {
    [$user, $site, $env] = logsEnvironment();
    fakeLogReader(fn (): array => ['success' => false, 'output' => 'Error: No such container: lifna-jane-main', 'exit_code' => 1]);

    $this->actingAs($user)
        ->get(route('environments.drupal-logs', [$site->slug, $env->slug, 'log' => 'access', 'fragment' => 1]))
        ->assertOk()
        ->assertSee('Could not read the access log')
        ->assertSee('No such container');
});

test('the cron log shows the last run of each scheduled job', function (): void {
    [$user, $site, $env] = logsEnvironment();
    EnvironmentWorker::factory()->for($env)->schedule('*/15 * * * *', 'drush cron')->create([
        'last_run_at' => now()->subMinutes(3),
        'last_run_ok' => false,
        'last_run_output' => 'Cron run failed: database went away',
    ]);
    EnvironmentWorker::factory()->for($env)->schedule('0 3 * * *', 'drush search-api:index')->create(['name' => 'Reindex']);

    $this->actingAs($user)
        ->get(route('environments.drupal-logs', [$site->slug, $env->slug, 'log' => 'cron']))
        ->assertOk()
        ->assertSee('Drupal cron')
        ->assertSee('Reindex')
        ->assertSee('Not run yet')
        ->assertSee('Failed')
        ->assertSee('Cron run failed: database went away');
});

test('the cron log points to workers when nothing is scheduled', function (): void {
    [$user, $site, $env] = logsEnvironment();

    $this->actingAs($user)
        ->get(route('environments.drupal-logs', [$site->slug, $env->slug, 'log' => 'cron']))
        ->assertOk()
        ->assertSee('No scheduled jobs')
        ->assertSee(route('sites.settings', [$site->slug, 'tab' => 'workers', 'env' => $env->slug]));
});

test('the deploy log shows the latest deploy and links earlier ones', function (): void {
    [$user, $site, $env] = logsEnvironment();
    $older = Deployment::create([
        'site_id' => $site->id, 'environment_id' => $env->id, 'branch' => 'main', 'commit_hash' => 'aaaaaaa1111',
        'status' => 'success', 'trigger' => 'manual', 'log' => 'older deploy log',
    ]);
    Deployment::create([
        'site_id' => $site->id, 'environment_id' => $env->id, 'branch' => 'main', 'commit_hash' => 'bbbbbbb2222',
        'status' => 'failed', 'trigger' => 'manual', 'log' => "Running composer install\nComposer failed",
    ]);

    $this->actingAs($user)
        ->get(route('environments.drupal-logs', [$site->slug, $env->slug, 'log' => 'deploy']))
        ->assertOk()
        ->assertSee('bbbbbbb')
        ->assertSee('Composer failed')
        ->assertDontSee('older deploy log')
        ->assertSee('Earlier deploys')
        ->assertSee(route('deployments.show', [$site->slug, $older]), false);
});

test('other people cannot read an environment\'s logs', function (): void {
    [, $site, $env] = logsEnvironment();

    $this->actingAs(User::factory()->create(['account_type' => 'customer']))
        ->get(route('environments.drupal-logs', [$site->slug, $env->slug, 'log' => 'access']))
        ->assertForbidden();
});

test('logs are a view of the site\'s Monitoring page with the environment picker', function (): void {
    [$user, $site, $env] = logsEnvironment();
    Environment::factory()->for($site)->create(['name' => 'develop', 'slug' => 'develop', 'type' => 'development', 'source_environment_id' => $env->id]);

    $html = (string) $this->actingAs($user)
        ->get(route('environments.drupal-logs', [$site->slug, $env->slug, 'log' => 'cron']))
        ->assertOk()
        ->assertSee('Monitoring')
        ->assertSee('aria-label="Monitoring views"', false)
        ->assertSee('data-environment-picker', false)
        ->assertSee('<option value="develop"', false)
        ->assertDontSee('aria-label="Environment sections"', false)
        ->getContent();

    expect($html)->toMatch('/aria-current="page"[^>]*>\s*Logs/');

    $this->actingAs($user)
        ->get(route('environments.drupal-logs', [$site->slug, $env->slug, 'env' => 'develop', 'log' => 'cron']))
        ->assertRedirect(route('environments.drupal-logs', [$site->slug, 'develop', 'log' => 'cron']));
});

test('the page opens without waiting for the server and then fetches the log', function (string $source): void {
    [$user, $site, $env] = logsEnvironment();
    $provisioner = new class extends MockSiteProvisioningService
    {
        public int $reads = 0;

        public function browserInstallPending(Environment $env): bool
        {
            $this->reads++;

            return false;
        }

        public function runDrushCommand(Environment $env, string $command): array
        {
            $this->reads++;

            return ['success' => true, 'output' => 'a line from the server', 'exit_code' => 0];
        }

        public function runUsageCommand(Environment $env, array $argv): array
        {
            $this->reads++;

            return ['success' => true, 'output' => 'a line from the server', 'exit_code' => 0];
        }
    };
    app()->instance(SiteProvisioningService::class, $provisioner);

    $html = (string) $this->actingAs($user)
        ->get(route('environments.drupal-logs', [$site->slug, $env->slug, 'log' => $source, 'lines' => 500]))
        ->assertOk()
        ->assertSee('Loading the log')
        ->assertDontSee('a line from the server')
        ->getContent();

    expect($provisioner->reads)->toBe(0)
        ->and(preg_match('/data-log-pending data-url="([^"]+)"/', $html, $match))->toBe(1);

    $this->get(html_entity_decode($match[1]))
        ->assertOk()
        ->assertSee('a line from the server')
        ->assertDontSee('data-log-pending', false)
        ->assertDontSee('<html', false);

    expect($provisioner->reads)->toBeGreaterThan(0);
})->with(['drupal', 'access', 'error']);

test('the cron and deploy logs come with the page, as they need no server', function (string $source): void {
    [$user, $site, $env] = logsEnvironment();

    $this->actingAs($user)
        ->get(route('environments.drupal-logs', [$site->slug, $env->slug, 'log' => $source]))
        ->assertOk()
        ->assertDontSee('data-log-pending', false);
})->with(['cron', 'deploy']);
