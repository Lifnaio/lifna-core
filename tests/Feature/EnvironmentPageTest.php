<?php

use App\Models\Action;
use App\Models\Agency;
use App\Models\Backup;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use App\Services\MockSiteProvisioningService;
use App\Services\SiteProvisioningService;
use Illuminate\Support\Facades\Queue;

test('environment shell controls render before their click handlers initialize', function (): void {
    config(['lifna.shell.token_secret' => 'test-token-secret', 'lifna.shell.webhook_secret' => 'test-webhook-secret']);
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create();
    $env = Environment::factory()->for($site)->create(['status' => 'active']);

    $this->actingAs($user)
        ->get(route('environments.show', [$site->slug, $env->slug]))
        ->assertOk()
        ->assertSeeInOrder([
            'data-start-url="' . route('environments.shell-start', [$site->slug, $env->slug]) . '"',
            'id="shell-modal"',
            "const openButtons = document.querySelectorAll('[data-shell-open]');",
        ], false);
});

test('environment tools call the browser terminal Console', function (): void {
    config(['lifna.shell.token_secret' => 'token-secret', 'lifna.shell.webhook_secret' => 'webhook-secret']);
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create();
    $env = Environment::factory()->for($site)->create(['status' => 'active']);

    $this->actingAs($user)
        ->get(route('environments.show', [$site->slug, $env->slug]))
        ->assertOk()
        ->assertSeeInOrder(['Open console', 'data-shell-open', 'id="shell-title"', 'Console'], false)
        ->assertDontSee('Close and reopen Shell', false);

    expect((new Action(['type' => 'shell']))->type_label)->toBe('Console session');
});

test('environment page groups controls and keeps active health copy calm', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create([
        'name' => 'Jane',
        'slug' => 'jane',
        'php_version' => '8.3',
    ]);
    $env = Environment::factory()->for($site)->create([
        'name' => 'main',
        'slug' => 'main',
        'type' => 'production',
        'branch' => 'main',
        'status' => 'active',
        'server_path' => '/srv/lifna/jane/main',
        'health_message' => 'Health checks passed (HTTP 200, Drupal bootstrap ok).',
        'deploy_mode' => 'manual',
    ]);
    $env->env_vars = ['STRIPE_SECRET_KEY' => 'sk_test_value'];
    $env->save();
    $featureEnv = Environment::factory()->for($site)->create([
        'name' => 'feature/translations',
        'slug' => 'feature-translations',
        'type' => 'preview',
        'branch' => 'feature/translations',
        'status' => 'active',
        'source_environment_id' => $env->id,
    ]);

    Action::create([
        'site_id' => $site->id,
        'environment_id' => $env->id,
        'user_id' => $user->id,
        'type' => 'cron',
        'status' => 'failed',
        'message' => 'Drush command terminated abnormally.',
        'created_at' => now()->subMinutes(2),
        'updated_at' => now()->subMinutes(2),
    ]);

    Backup::create([
        'site_id' => $site->id,
        'environment_id' => $env->id,
        'type' => 'pre_deploy',
        'status' => 'complete',
        'storage_disk' => 'local',
        'size_bytes' => 1024,
        'expires_at' => now()->addDays(30),
        'created_at' => now()->subHours(2),
        'updated_at' => now()->subHours(2),
    ]);

    $this->actingAs($user)
        ->get(route('environments.show', [$site->slug, $env->slug]))
        ->assertOk()
        ->assertSee('data-site-nav', false)
        ->assertSee('href="' . route('sites.show', $site->slug) . '"', false)
        ->assertSee('href="' . route('sites.environments', $site->slug) . '"', false)
        ->assertSee('aria-current="page"', false)
        ->assertSee('href="' . route('environments.show', [$site->slug, 'feature-translations']) . '"', false)
        ->assertSee('Live site')
        ->assertSee('Clear caches')
        ->assertSee('data-primary-deploy-form', false)
        ->assertSee('Run cron now')
        ->assertSee('Admin login')
        ->assertSee('form="admin-login-main"', false)
        ->assertSee(route('environments.admin-login', [$site->slug, $env->slug]), false)
        ->assertSee('Recent activity')
        ->assertSee('wait until someone releases them.')
        ->assertSee('icon="lucide:file-text"', false)
        ->assertSee('icon="lucide:rotate-cw"', false)
        ->assertSee('View technical log')
        ->assertSee('Retry')
        ->assertSee('id="database"', false)
        ->assertSee('Database console')
        ->assertSee('id="copy-data"', false)
        ->assertSee('id="settings"', false)
        ->assertSee('Look closer')
        ->assertSee('href="' . route('sites.radar', [$site->slug, 'env' => $env->slug]) . '"', false)
        ->assertSee(route('sites.backups', [$site->slug, 'env' => $env->slug]))
        ->assertSee(route('sites.settings', [$site->slug, 'tab' => 'variables', 'env' => $env->slug]))
        ->assertSee('Runtime')
        ->assertSee('Last backup')
        ->assertDontSee('None yet')
        ->assertDontSee('More than a day old')
        ->assertDontSee('ssh lifna@')
        ->assertDontSee('coming soon')
        ->assertDontSee('aria-label="Environment sections"', false)
        ->assertDontSee('data-env-tabs', false)
        ->assertDontSee('data-feature-modal-url', false)
        ->assertDontSee('Something needs fixing')
        ->assertDontSee('sk_test_value');
});

test('environment github tab shows that it opens the external repository', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create([
        'slug' => 'jane',
        'git_provider' => 'github',
        'git_remote_url' => 'git@github.com:example/jane.git',
    ]);
    $env = Environment::factory()->for($site)->create([
        'slug' => 'main',
        'type' => 'production',
    ]);

    $this->actingAs($user)
        ->get(route('environments.show', [$site->slug, $env->slug]))
        ->assertOk()
        ->assertSee('Repository on GitHub')
        ->assertSee('aria-label="Repository on GitHub (opens in a new tab)"', false)
        ->assertSee('target="_blank"', false)
        ->assertSee('icon="lucide:external-link"', false);
});

test('deploy endpoint returns a live progress panel for an ajax request', function (): void {
    Queue::fake();

    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['slug' => 'jane']);
    $env = Environment::factory()->for($site)->create([
        'name' => 'main',
        'slug' => 'main',
        'status' => 'active',
        'branch' => 'main',
    ]);

    $response = $this->actingAs($user)
        ->withHeaders(['Accept' => 'application/json'])
        ->post(route('deployments.deploy', [$site->slug, $env->slug]))
        ->assertOk()
        ->assertJsonPath('message', 'Deployment accepted. Progress will appear below.');

    expect($response->json('action_id'))->toBeInt()
        ->and($response->json('status_html'))->toContain('Creating pre-deployment backup')
        ->and($response->json('status_html'))->toContain('data-operation-log');
});

test('deploy endpoint prevents a duplicate deployment while one is queued', function (): void {
    Queue::fake();

    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['slug' => 'jane']);
    $env = Environment::factory()->for($site)->create(['slug' => 'main', 'status' => 'active']);

    $this->actingAs($user)
        ->withHeaders(['Accept' => 'application/json'])
        ->post(route('deployments.deploy', [$site->slug, $env->slug]))
        ->assertOk();

    $this->actingAs($user)
        ->withHeaders(['Accept' => 'application/json'])
        ->post(route('deployments.deploy', [$site->slug, $env->slug]))
        ->assertConflict()
        ->assertJsonPath('message', 'A deployment is already in progress.');
});

test('active deployment uses a compact chronological step timeline', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['slug' => 'jane']);
    $env = Environment::factory()->for($site)->create(['name' => 'production', 'slug' => 'main', 'status' => 'deploying']);
    Action::create([
        'site_id' => $site->id,
        'environment_id' => $env->id,
        'user_id' => $user->id,
        'type' => 'deploy',
        'status' => 'running',
        'progress' => 35,
        'message' => 'Installing Composer dependencies...',
        'metadata' => ['branch' => 'main', 'trigger' => 'manual'],
        'steps' => [
            ['key' => 'backup', 'label' => 'Creating pre-deployment backup', 'status' => 'success'],
            ['key' => 'composer', 'label' => 'Installing Composer dependencies', 'status' => 'running'],
            ['key' => 'health', 'label' => 'Running health checks', 'status' => 'pending'],
        ],
        'started_at' => now(),
    ]);

    $this->actingAs($user)
        ->get(route('environments.show', [$site->slug, $env->slug]))
        ->assertOk()
        ->assertSee('Deploying to Production')
        ->assertSee('data-operation-steps', false)
        ->assertSeeInOrder(['data-step-key="backup"', 'Done: ', 'data-step-key="composer"', 'aria-current="step"', 'In progress: ', 'data-step-key="health"', 'Not started: '], false)
        ->assertDontSee('bg-accent-soft px-3 py-2', false)
        ->assertSee('lifna:action-complete', false)
        ->assertSee('window.location.reload()', false)
        ->assertSee('data-operation-log', false)
        ->assertDontSee('>View logs<', false);
});

test('first provisioning is headed as setting up the site, not a deploy', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['name' => 'Kestrel Ceramics', 'slug' => 'kestrel', 'status' => 'provisioning']);
    Action::create([
        'site_id' => $site->id,
        'user_id' => $user->id,
        'type' => 'provision',
        'status' => 'running',
        'progress' => 35,
        'steps' => [
            ['key' => 'allocate', 'label' => 'Allocating resources', 'status' => 'success'],
            ['key' => 'environment', 'label' => 'Creating the Drupal environment', 'status' => 'running'],
        ],
        'started_at' => now(),
    ]);

    $this->actingAs($user)
        ->get(route('sites.show', $site->slug))
        ->assertOk()
        ->assertSee('Setting up Kestrel Ceramics')
        ->assertDontSee('Deploying to this environment');
});

test('control panel can open a drupal admin one-time login link', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['slug' => 'jane']);
    $env = Environment::factory()->for($site)->create([
        'name' => 'main',
        'slug' => 'main',
        'type' => 'production',
        'server_path' => 'runtime-main-data',
        'url' => 'https://main.jane.lifna.test',
    ]);

    app()->instance(SiteProvisioningService::class, new class extends MockSiteProvisioningService
    {
        public string $command = '';

        public function runDrushCommand(Environment $env, string $command): array
        {
            $this->command = $command;

            return [
                'success' => true,
                'output' => "https://main.jane.lifna.test/user/reset/1/abc/login\n",
                'exit_code' => 0,
            ];
        }
    });

    $this->actingAs($user)
        ->post(route('environments.admin-login', [$site->slug, $env->slug]))
        ->assertRedirect('https://main.jane.lifna.test/user/reset/1/abc/login');

    $action = $site->actions()->where('type', 'drupal_admin_login')->first();

    expect($action)->not->toBeNull()
        ->and($action->status)->toBe('success')
        ->and($action->log)->not->toContain('/user/reset/1/abc/login');
});

test('control panel can request a drupal admin login url over ajax', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['slug' => 'jane']);
    $env = Environment::factory()->for($site)->create([
        'name' => 'main',
        'slug' => 'main',
        'type' => 'production',
        'server_path' => 'runtime-main-data',
        'url' => 'https://main.jane.lifna.test',
    ]);

    app()->instance(SiteProvisioningService::class, new class extends MockSiteProvisioningService
    {
        public function runDrushCommand(Environment $env, string $command): array
        {
            return [
                'success' => true,
                'output' => "https://main.jane.lifna.test/user/reset/1/abc/login\n",
                'exit_code' => 0,
            ];
        }
    });

    $this->actingAs($user)
        ->withHeaders(['Accept' => 'application/json'])
        ->post(route('environments.admin-login', [$site->slug, $env->slug]))
        ->assertOk()
        ->assertJson([
            'url' => 'https://main.jane.lifna.test/user/reset/1/abc/login',
        ]);
});

test('drupal admin login fails cleanly when drush does not return a url', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['slug' => 'jane']);
    $env = Environment::factory()->for($site)->create([
        'slug' => 'main',
        'server_path' => 'runtime-main-data',
    ]);

    app()->instance(SiteProvisioningService::class, new class extends MockSiteProvisioningService
    {
        public function runDrushCommand(Environment $env, string $command): array
        {
            return [
                'success' => true,
                'output' => 'No user found.',
                'exit_code' => 0,
            ];
        }
    });

    $this->actingAs($user)
        ->from(route('environments.show', [$site->slug, $env->slug]))
        ->post(route('environments.admin-login', [$site->slug, $env->slug]))
        ->assertRedirect(route('environments.show', [$site->slug, $env->slug]))
        ->assertSessionHasErrors(['error']);

    expect($site->actions()->where('type', 'drupal_admin_login')->first())
        ->status->toBe('failed');
});

test('drupal admin login ajax reports when drush does not return a url', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['slug' => 'jane']);
    $env = Environment::factory()->for($site)->create([
        'slug' => 'main',
        'server_path' => 'runtime-main-data',
    ]);

    app()->instance(SiteProvisioningService::class, new class extends MockSiteProvisioningService
    {
        public function runDrushCommand(Environment $env, string $command): array
        {
            return [
                'success' => true,
                'output' => 'No user found.',
                'exit_code' => 0,
            ];
        }
    });

    $this->actingAs($user)
        ->withHeaders(['Accept' => 'application/json'])
        ->post(route('environments.admin-login', [$site->slug, $env->slug]))
        ->assertUnprocessable()
        ->assertJson([
            'message' => 'Drush did not return a Drupal admin login link.',
        ]);
});

test('drupal admin login reports a server that cannot be reached', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['slug' => 'acme']);
    $env = Environment::factory()->for($site)->create([
        'slug' => 'develop',
        'type' => 'develop',
        'server_path' => 'runtime-develop-data',
    ]);

    app()->instance(SiteProvisioningService::class, new class extends MockSiteProvisioningService
    {
        public function runDrushCommand(Environment $env, string $command): array
        {
            throw new RuntimeException('The server is not connected.');
        }
    });

    $this->actingAs($user)
        ->postJson(route('environments.admin-login', [$site->slug, $env->slug]))
        ->assertUnprocessable()
        ->assertJson(['message' => 'Could not create a Drupal admin login link. Check the environment health and try again.']);

    expect($site->actions()->where('type', 'drupal_admin_login')->first())
        ->status->toBe('failed');
});

test('menu items submit their form so page scripts can handle it', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['slug' => 'acme']);
    $env = Environment::factory()->for($site)->create(['slug' => 'develop', 'type' => 'develop', 'server_path' => 'runtime-develop-data']);

    // submit() skips the submit event, so the browser followed the redirect to Drupal itself and form-action blocked it.
    $this->actingAs($user)
        ->get(route('environments.show', [$site->slug, $env->slug]))
        ->assertOk()
        ->assertSeeInOrder(['type="submit"', 'form="admin-login-develop"'], false)
        ->assertSee('data-submit-form="run-cron-develop"', false)
        ->assertSee('?.requestSubmit();', false)
        ->assertDontSee('?.submit();', false);
});

test('drupal logs page groups matching watchdog errors in a table', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['slug' => 'jane']);
    $env = Environment::factory()->for($site)->create([
        'name' => 'main',
        'slug' => 'main',
        'type' => 'production',
    ]);

    app()->instance(SiteProvisioningService::class, new class extends MockSiteProvisioningService
    {
        public function runDrushCommand(Environment $env, string $command): array
        {
            return [
                'success' => true,
                'output' => <<<'LOG'
-------- ------------- ---------- -------- --------------------------------
 ID       Date          Type       Severity Message
-------- ------------- ---------- -------- --------------------------------
 11498   22/Jul 09:43  language   Error    The
                                           "settle-helper-editor-interface"
                                           plugin does not exist.
 11497   22/Jul 09:42  language   Error    The
                                           "settle-helper-editor-interface"
                                           plugin does not exist.
 11496   22/Jul 09:41  php        Warning  Missing optional image style.
-------- ------------- ---------- -------- --------------------------------
LOG,
                'exit_code' => 0,
            ];
        }
    });

    $this->actingAs($user)
        ->get(route('environments.drupal-logs', [$site->slug, $env->slug, 'modal' => 1]))
        ->assertOk()
        ->assertSee('<table', false)
        ->assertSee('grouped by matching type, severity, and message')
        ->assertSee('<span class="font-mono text-xs">2</span>', false)
        ->assertSee('#11498')
        ->assertSee('first #11497')
        ->assertSee('settle-helper-editor-interface')
        ->assertSee('Missing optional image style.');
});

test('cron tells users to complete the installer before running drush', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['slug' => 'jane']);
    $env = Environment::factory()->for($site)->create([
        'name' => 'main',
        'slug' => 'main',
        'type' => 'production',
        'status' => 'active',
        'server_path' => 'runtime-main-data',
        'url' => 'https://main.jane.lifna.test',
    ]);

    $provisioner = new class extends MockSiteProvisioningService
    {
        public int $drushRuns = 0;

        public function browserInstallPending(Environment $env): bool
        {
            return true;
        }

        public function runDrushCommand(Environment $env, string $command): array
        {
            $this->drushRuns++;

            return parent::runDrushCommand($env, $command);
        }
    };
    app()->instance(SiteProvisioningService::class, $provisioner);

    $this->actingAs($user)
        ->from(route('environments.show', [$site->slug, $env->slug]))
        ->post(route('environments.run-cron', [$site->slug, $env->slug]))
        ->assertRedirect(route('environments.show', [$site->slug, $env->slug]))
        ->assertSessionHasErrors(['error']);

    $action = $site->actions()->where('type', 'cron')->first();

    expect($provisioner->drushRuns)->toBe(0)
        ->and($action)->not->toBeNull()
        ->and($action->status)->toBe('failed')
        ->and($action->message)->toContain('Complete the browser installer')
        ->and($action->log)->toContain('Complete the browser installer');
});

test('drupal logs explain installer pending state without running watchdog', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['slug' => 'jane']);
    $env = Environment::factory()->for($site)->create([
        'name' => 'main',
        'slug' => 'main',
        'type' => 'production',
        'status' => 'active',
        'server_path' => 'runtime-main-data',
        'url' => 'https://main.jane.lifna.test',
    ]);

    $provisioner = new class extends MockSiteProvisioningService
    {
        public int $drushRuns = 0;

        public function browserInstallPending(Environment $env): bool
        {
            return true;
        }

        public function runDrushCommand(Environment $env, string $command): array
        {
            $this->drushRuns++;

            return parent::runDrushCommand($env, $command);
        }
    };
    app()->instance(SiteProvisioningService::class, $provisioner);

    $this->actingAs($user)
        ->get(route('environments.drupal-logs', [$site->slug, $env->slug, 'modal' => 1]))
        ->assertOk()
        ->assertSee('Drupal installer is pending')
        ->assertSee('Open installer')
        ->assertDontSee('Could not read logs');

    expect($provisioner->drushRuns)->toBe(0);
});

test('scheduled cron skips environments waiting for the browser installer', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create([
        'slug' => 'jane',
        'status' => 'active',
    ]);
    Environment::factory()->for($site)->create([
        'name' => 'main',
        'slug' => 'main',
        'type' => 'production',
        'status' => 'active',
        'server_path' => 'runtime-main-data',
        'url' => 'https://main.jane.lifna.test',
    ]);

    $provisioner = new class extends MockSiteProvisioningService
    {
        public int $drushRuns = 0;

        public function browserInstallPending(Environment $env): bool
        {
            return true;
        }

        public function runDrushCommand(Environment $env, string $command): array
        {
            $this->drushRuns++;

            return parent::runDrushCommand($env, $command);
        }
    };
    app()->instance(SiteProvisioningService::class, $provisioner);

    $this->artisan('lifna:run-drupal-cron')
        ->expectsOutput('Skipping jane/main: Drupal installer is pending.')
        ->expectsOutput('Queued Drupal cron for 0 site(s).')
        ->assertExitCode(0);

    expect($provisioner->drushRuns)->toBe(0)
        ->and(Action::where('type', 'cron')->count())->toBe(0);
});

test('failed environment page surfaces the current issue', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['slug' => 'jane']);
    $env = Environment::factory()->for($site)->create([
        'name' => 'main',
        'slug' => 'main',
        'type' => 'production',
        'status' => 'failed',
        'health_message' => 'Container failed health check.',
    ]);

    Action::create([
        'site_id' => $site->id,
        'environment_id' => $env->id,
        'user_id' => $user->id,
        'type' => 'deploy',
        'status' => 'failed',
        'message' => 'Deploy failed during health check.',
        'created_at' => now()->subMinutes(4),
        'updated_at' => now()->subMinutes(4),
    ]);

    $this->actingAs($user)
        ->get(route('environments.show', [$site->slug, $env->slug]))
        ->assertOk()
        ->assertSee('Something needs fixing')
        ->assertSee('Container failed health check.')
        ->assertSee('View the log');
});

test('recent activity shows type icons, collapses cron runs and trims commit messages', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['slug' => 'jane']);
    $env = Environment::factory()->for($site)->create(['name' => 'main', 'slug' => 'main', 'status' => 'active']);

    $make = fn (array $attrs, int $minutesAgo) => Action::create([
        'site_id' => $site->id,
        'environment_id' => $env->id,
        'status' => 'success',
        'created_at' => now()->subMinutes($minutesAgo),
        'updated_at' => now()->subMinutes($minutesAgo),
        ...$attrs,
    ]);

    $make(['type' => 'deploy', 'message' => 'Deploy main to main completed in 63s.', 'duration_seconds' => 63, 'metadata' => ['branch' => 'main']], 2);
    $make(['type' => 'cron', 'message' => 'Cron ran for jane/main.'], 7);
    $make(['type' => 'code_push', 'message' => "Merge pull request #3 from c-archer/run-549\n\nSecurity: update twig/twig", 'metadata' => [
        'branch' => 'main', 'commit_hash' => '75c09d77f9abcdef', 'commit_url' => 'https://github.com/c-archer/jane/commit/75c09d77f9abcdef', 'deployment_status' => 'deployed',
    ]], 19);
    foreach ([31, 46, 60] as $minutes) {
        $make(['type' => 'cron', 'message' => 'Cron ran for jane/main.'], $minutes);
    }

    $response = $this->actingAs($user)->get(route('environments.show', [$site->slug, $env->slug]))->assertOk();

    $response->assertSee('icon="lucide:rocket"', false)
        ->assertSee('icon="lucide:clock-3"', false)
        ->assertSee('icon="lucide:github"', false)
        ->assertSee('1m 3s')
        ->assertDontSee('completed in 63s.')
        ->assertDontSee('Cron ran for jane/main.')
        ->assertSee('#3 Security: update twig/twig')
        ->assertSee('75c09d7')
        ->assertSee('Deployed')
        ->assertSee('3 runs')
        ->assertSee('Show all 3 runs')
        ->assertSee('All activity');

    expect(substr_count((string) $response->getContent(), 'data-activity-row'))->toBe(4);
});

test('connection info lists a labelled clone command for GitHub sites', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create([
        'git_provider' => 'github',
        'git_remote_url' => 'git@github.com:acme/shop.git',
    ]);
    $env = Environment::factory()->for($site)->create(['status' => 'active']);

    $this->actingAs($user)
        ->get(route('environments.show', [$site->slug, $env->slug]))
        ->assertOk()
        ->assertSeeInOrder(['Work on it locally', 'Clone the repository', 'git clone https://github.com/acme/shop.git', 'Runtime', 'PHP', 'Database', 'Email'])
        ->assertSee('data-copy-command="git clone https://github.com/acme/shop.git"', false)
        ->assertSee('aria-label="Copy the clone the repository command"', false);
});

test('the database console opens in a popup on the environment page and its old address goes there', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create();
    $env = Environment::factory()->for($site)->create(['status' => 'active']);

    $this->actingAs($user)
        ->get(route('environments.show', [$site->slug, $env->slug]))
        ->assertOk()
        ->assertSeeInOrder(['id="database"', 'data-lifna-open="database-dialog"', 'Database console', '<dialog id="database-dialog"', 'Run query'], false);

    $this->actingAs($user)
        ->get(route('environments.db-console', [$site->slug, $env->slug]))
        ->assertRedirect(route('environments.show', [$site->slug, $env->slug]) . '#database');
});

test('restarting the installer resets a pending install and records the action', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['slug' => 'jane']);
    $env = Environment::factory()->for($site)->create(['name' => 'main', 'slug' => 'main', 'type' => 'production', 'status' => 'active']);

    $provisioner = new class extends MockSiteProvisioningService
    {
        public int $resets = 0;

        public function browserInstallPending(Environment $env): bool
        {
            return true;
        }

        public function restartBrowserInstall(Environment $env): array
        {
            $this->resets++;

            return parent::restartBrowserInstall($env);
        }
    };
    app()->instance(SiteProvisioningService::class, $provisioner);

    $this->actingAs($user)
        ->from(route('sites.show', $site->slug))
        ->post(route('environments.restart-installer', [$site->slug, $env->slug]))
        ->assertRedirect(route('sites.show', $site->slug))
        ->assertSessionHas('success');

    $action = $site->actions()->where('type', 'installer_reset')->first();

    expect($provisioner->resets)->toBe(1)
        ->and($action?->status)->toBe('success')
        ->and($action?->type_label)->toBe('Installer reset');
});

test('restarting the installer leaves an installed site alone', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['slug' => 'jane']);
    $env = Environment::factory()->for($site)->create(['name' => 'main', 'slug' => 'main', 'type' => 'production', 'status' => 'active']);

    $this->actingAs($user)
        ->from(route('sites.show', $site->slug))
        ->post(route('environments.restart-installer', [$site->slug, $env->slug]))
        ->assertSessionHasErrors(['error']);

    expect($site->actions()->where('type', 'installer_reset')->first()?->status)->toBe('failed');
});

test('only site owners can restart the installer', function (): void {
    $owner = User::factory()->create(['account_type' => 'customer']);
    $stranger = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($owner)->create(['slug' => 'jane']);
    $env = Environment::factory()->for($site)->create(['slug' => 'main']);

    $this->actingAs($stranger)
        ->post(route('environments.restart-installer', [$site->slug, $env->slug]))
        ->assertForbidden();

    expect($site->actions()->where('type', 'installer_reset')->exists())->toBeFalse();
});

test('connection info hides CLI commands from people who cannot manage the site', function (): void {
    $owner = User::factory()->create(['account_type' => 'customer']);
    $agency = Agency::factory()->create();
    $member = User::factory()->create(['account_type' => 'customer']);
    $agency->members()->attach($member->id, ['role' => 'member']);
    $site = Site::factory()->for($owner)->create(['agency_id' => $agency->id]);
    $env = Environment::factory()->for($site)->create(['status' => 'active']);

    $this->actingAs($member)
        ->get(route('environments.show', [$site->slug, $env->slug]))
        ->assertOk()
        ->assertDontSee('lifna shell')
        ->assertDontSee('brew install lifnaio/tap/lifna');
});

test('a running sync on the environment page is labelled as a sync and can be cancelled from there', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['slug' => 'jane']);
    $env = Environment::factory()->for($site)->create(['name' => 'develop', 'slug' => 'develop', 'status' => 'syncing']);
    $action = Action::create([
        'site_id' => $site->id,
        'environment_id' => $env->id,
        'user_id' => $user->id,
        'type' => 'sync',
        'status' => 'running',
        'progress' => 20,
        'message' => 'Syncing composer dependencies (modules)...',
        'started_at' => now(),
    ]);

    $this->actingAs($user)
        ->get(route('environments.show', [$site->slug, $env->slug]))
        ->assertOk()
        ->assertSee('Syncing develop')
        ->assertSee(route('actions.cancel', [$site->slug, $action->id]), false);

    $this->actingAs($user)->post(route('actions.cancel', [$site->slug, $action->id]))->assertRedirect();

    expect($action->fresh()->status)->toBe('cancelled')
        ->and($env->fresh()->status)->toBe('active');
});

test('the old per-environment backups and performance pages go to the site pages with the environment picked', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create();
    $env = Environment::factory()->for($site)->create(['status' => 'active']);

    $this->actingAs($user)
        ->get(route('backups.index', [$site->slug, $env->slug]))
        ->assertRedirect(route('sites.backups', [$site->slug, 'env' => $env->slug]));
});

test('a preview filled by a copy says where its code came from and that production needs the upgrade', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['slug' => 'acme', 'drupal_version' => '10']);
    $main = Environment::factory()->for($site)->create(['name' => 'main', 'slug' => 'main', 'type' => 'production', 'runtime_versions' => ['drupal' => '10.6.24']]);
    $preview = Environment::factory()->for($site)->create([
        'name' => 'drupal-11-upgrade', 'slug' => 'drupal-11-upgrade', 'type' => 'preview', 'branch' => 'drupal-11-upgrade', 'status' => 'active',
        'health_ok' => true, 'last_health_check_at' => '2026-12-28 00:00:00', 'health_message' => 'Health checks passed (HTTP 200, Drupal bootstrap ok).', 'deploy_mode' => 'auto',
    ]);
    Action::create([
        'site_id' => $site->id, 'environment_id' => $preview->id, 'type' => 'sync', 'status' => 'success',
        'message' => 'Copied code, database and files from Production.', 'metadata' => ['source_id' => $main->id, 'mode' => 'full'],
    ]);
    $this->travelTo('2026-12-28');

    $this->actingAs($user)
        ->get(route('environments.show', [$site->slug, $preview->slug]))
        ->assertOk()
        ->assertSee('Production still needs upgrading to Drupal 11')
        ->assertSee('Not deployed yet')
        ->assertSee('Copied from Production')
        ->assertSee('is deployed straight away.')
        ->assertSee('Health checks passing')
        ->assertDontSee('HTTP 200');

    $this->actingAs($user)
        ->get(route('environments.show', [$site->slug, $main->slug]))
        ->assertSee('Upgrade this site to Drupal 11')
        ->assertDontSee('Production still needs upgrading');
});

test('a push waiting for release does not hide how the last deploy went', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create();
    $env = Environment::factory()->for($site)->create(['type' => 'production', 'status' => 'active']);
    $deploy = fn (string $status) => App\Models\Deployment::create(['site_id' => $site->id, 'environment_id' => $env->id, 'branch' => 'main', 'status' => $status]);
    $lastDeploy = fn (): string => collect(app(App\Services\SiteOverview::class)->environmentStats($site, $env))->firstWhere('label', 'Last deploy')['value'];

    $deploy('queued');
    expect($lastDeploy())->toBe('Waiting for release');

    $deploy('success');
    $deploy('queued');
    expect($lastDeploy())->toBe('Succeeded');
});
