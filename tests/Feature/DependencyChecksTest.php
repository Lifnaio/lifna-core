<?php

use App\Jobs\SecurityUpdateCheckJob;
use App\Models\Environment;
use App\Models\PilotTask;
use App\Models\Site;
use App\Models\User;
use App\Services\EndOfLifeService;
use App\Services\JavaScriptAuditService;
use App\Services\JavaScriptLockfileParser;
use App\Services\MockSiteProvisioningService;
use App\Services\PilotSecurityService;
use App\Services\SiteProvisioningService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
    $this->travelTo(now()->setDate(2026, 12, 17)->startOfDay());
});

function dependencyInventoryProvisioner(array $inventory, bool $success = true): SiteProvisioningService
{
    return new class($inventory, $success) extends MockSiteProvisioningService
    {
        public array $inventoried = [];

        public function __construct(private readonly array $inventory, private readonly bool $success) {}

        public function runGitCommand(Environment $env, array $args): array
        {
            return ['success' => true, 'output' => str_repeat('c', 40), 'exit_code' => 0];
        }

        public function collectDependencyInventory(Environment $env): array
        {
            $this->inventoried[] = $env->slug;
            if (! $this->success) {
                return ['success' => false, 'output' => '', 'exit_code' => 125, 'error_output' => 'Error: No such container'];
            }
            $lockfiles = $env->type === 'production' ? ($this->inventory['lockfiles'] ?? []) : [];

            return ['success' => true, 'output' => json_encode([
                ...$this->inventory,
                'lockfiles' => base64_encode(gzencode(json_encode((object) $lockfiles))),
            ]), 'exit_code' => 0, 'error_output' => ''];
        }
    };
}

function packageLockV3(array $packages): string
{
    $entries = ['' => ['name' => 'theme', 'version' => '1.0.0']];
    foreach ($packages as $path => $version) {
        $entries[$path] = ['version' => $version];
    }

    return json_encode(['lockfileVersion' => 3, 'packages' => $entries]);
}

test('lockfile parser reads npm v1 and v3 lockfiles', function (): void {
    $parser = new JavaScriptLockfileParser;

    expect($parser->packages('package-lock.json', packageLockV3([
        'node_modules/lodash' => '4.17.20',
        'node_modules/@babel/core' => '7.24.0',
        'node_modules/a/node_modules/lodash' => '3.10.1',
        'node_modules/workspace' => 'file:../workspace',
    ])))->toBe(['@babel/core' => ['7.24.0'], 'lodash' => ['4.17.20', '3.10.1']]);

    expect($parser->packages('npm-shrinkwrap.json', json_encode(['lockfileVersion' => 1, 'dependencies' => [
        'minimist' => ['version' => '1.2.5', 'dependencies' => ['ms' => ['version' => '2.0.0']]],
    ]])))->toBe(['minimist' => ['1.2.5'], 'ms' => ['2.0.0']]);

    expect($parser->packages('package-lock.json', 'not json'))->toBe([]);
});

test('lockfile parser reads Yarn 1 and Yarn 2+ lockfiles', function (): void {
    $parser = new JavaScriptLockfileParser;

    $yarnOne = <<<'LOCK'
    # yarn lockfile v1


    "@babel/code-frame@^7.0.0", "@babel/code-frame@^7.10.4":
      version "7.12.13"
      resolved "https://registry.yarnpkg.com/@babel/code-frame/-/code-frame-7.12.13.tgz"

    lodash@^4.17.15:
      version "4.17.15"
    LOCK;
    expect($parser->packages('web/themes/custom/acme/yarn.lock', $yarnOne))
        ->toBe(['@babel/code-frame' => ['7.12.13'], 'lodash' => ['4.17.15']]);

    $berry = <<<'LOCK'
    __metadata:
      version: 8
      cacheKey: 10

    "acme@workspace:.":
      version: 0.0.0-use.local

    "axios@npm:^1.6.0":
      version: 1.6.0
      resolution: "axios@npm:1.6.0"
    LOCK;
    expect($parser->packages('yarn.lock', $berry))->toBe(['acme' => ['0.0.0-use.local'], 'axios' => ['1.6.0']]);
});

test('npm advisory ranges match the versions they affect', function (string $version, string $range, bool $expected): void {
    expect(app(JavaScriptAuditService::class)->satisfies($version, $range))->toBe($expected);
})->with([
    ['4.17.20', '<4.17.21', true],
    ['4.17.21', '<4.17.21', false],
    ['1.6.0', '>=1.0.0 <1.6.4', true],
    ['0.9.0', '>=1.0.0 <1.6.4', false],
    ['2.1.0', '>= 2.0.0 < 2.1.1 || >=3.0.0 <3.0.2', true],
    ['3.0.2', '>=2.0.0 <2.1.1 || >=3.0.0 <3.0.2', false],
    ['1.2.3-beta.1', '<1.2.3', true],
    ['5.0.0', '*', true],
    ['5.0.0', '^4.0.0 weird', true],
]);

test('JavaScript audit asks the npm registry and keeps only vulnerable installed versions', function (): void {
    Http::fake(['registry.npmjs.org/*' => Http::response([
        'lodash' => [[
            'id' => 1106913, 'url' => 'https://github.com/advisories/GHSA-35jh-r3h4-6jhm', 'title' => 'Command Injection in lodash',
            'severity' => 'high', 'vulnerable_versions' => '<4.17.21',
        ]],
        'minimist' => [['id' => 1, 'title' => 'Prototype Pollution', 'severity' => 'moderate', 'vulnerable_versions' => '<1.2.6']],
    ])]);

    $result = app(JavaScriptAuditService::class)->audit([
        'web/themes/custom/acme/package-lock.json' => packageLockV3(['node_modules/lodash' => '4.17.20', 'node_modules/minimist' => '1.2.8']),
        'yarn.lock' => "lodash@^4.17.0:\n  version \"4.17.21\"\n",
    ]);

    expect($result['packages'])->toBe(2)
        ->and($result['lockfiles'])->toBe(['web/themes/custom/acme/package-lock.json', 'yarn.lock'])
        ->and($result['advisories'])->toHaveCount(1)
        ->and($result['advisories'][0])->toMatchArray([
            'package' => 'lodash', 'version' => '4.17.20', 'severity' => 'high', 'advisory_id' => '1106913',
            'lockfiles' => ['web/themes/custom/acme/package-lock.json'],
        ]);
    Http::assertSent(fn ($request): bool => $request['lodash'] === ['4.17.20', '4.17.21'] && $request['minimist'] === ['1.2.8']);
});

test('end-of-life status warns before and after the date', function (string $product, string $version, string $state): void {
    expect(app(EndOfLifeService::class)->status($product, $product, $version)['state'])->toBe($state);
})->with([
    'Drupal 10 ended' => ['drupal', '10.6.2', 'end_of_life'],
    'PHP 8.2 ends this month' => ['php', '8.2.29', 'ending_soon'],
    'PHP 8.4 supported' => ['php', '8.4.3', 'supported'],
    'Node 20 ended' => ['node', '20.11.0', 'end_of_life'],
    'MariaDB 11.4 LTS supported' => ['mariadb', '11.4.4', 'supported'],
    'unknown cycle' => ['php', '9.9.0', 'unknown'],
]);

test('a bare major version uses its newest release line', function (): void {
    $status = app(EndOfLifeService::class)->status('drupal', 'drupal', '10');

    expect($status['cycle'])->toBe('10.6')->and($status['state'])->toBe('end_of_life');
});

test('refreshing end-of-life data replaces the bundled dates and keeps products it could not fetch', function (): void {
    Cache::forget(EndOfLifeService::CACHE_KEY);
    Http::fake([
        'endoflife.date/api/v1/products/php' => Http::response(['result' => ['releases' => [
            ['name' => '8.4', 'eolFrom' => '2026-12-20'],
        ]]]),
        '*' => Http::response([], 500),
    ]);

    expect(app(EndOfLifeService::class)->refresh())->toBe(1);

    $service = app(EndOfLifeService::class);
    expect($service->status('php', 'php', '8.4.1')['state'])->toBe('ending_soon')
        ->and($service->status('drupal', 'drupal', '10.6.0')['state'])->toBe('end_of_life');
});

test('the nightly audit records JavaScript advisories and every environment runtime', function (): void {
    Queue::fake();
    Http::fake(['registry.npmjs.org/*' => Http::response(['lodash' => [['id' => 7, 'title' => 'Prototype Pollution', 'severity' => 'critical', 'vulnerable_versions' => '<4.17.12']]])]);
    $site = Site::factory()->create();
    $production = Environment::factory()->create(['site_id' => $site->id]);
    $staging = Environment::factory()->create(['site_id' => $site->id, 'type' => 'staging', 'name' => 'staging', 'slug' => 'staging']);
    $pilot = Environment::factory()->create(['site_id' => $site->id, 'type' => 'preview', 'name' => 'pilot', 'slug' => 'pilot']);
    PilotTask::create(['site_id' => $site->id, 'type' => 'security_update', 'environment_id' => $pilot->id]);
    $provisioner = dependencyInventoryProvisioner([
        'php' => '8.3.14', 'drupal' => '10.6.1', 'node' => '20.11.0', 'database' => '11.4.4-MariaDB-ubu2404',
        'lockfiles' => ['web/themes/custom/acme/package-lock.json' => packageLockV3(['node_modules/lodash' => '4.17.11'])],
    ]);

    (new SecurityUpdateCheckJob($site))->handle(app(PilotSecurityService::class), $provisioner);

    $audit = $site->securityAudits()->firstOrFail();
    expect($provisioner->inventoried)->toEqualCanonicalizing(['main', 'staging'])
        ->and($audit->status)->toBe('secure')
        ->and($audit->javascript_result['advisories'][0]['package'])->toBe('lodash')
        ->and($production->refresh()->runtime_versions)->toMatchArray(['php' => '8.3.14', 'drupal' => '10.6.1'])
        ->and($staging->refresh()->runtime_versions_checked_at)->not->toBeNull()
        ->and($site->pilotEvents()->where('type', 'javascript_audit_completed')->value('message'))
        ->toBe('JavaScript audit completed: 1 advisory in 1 lockfile.');
});

test('a failed inventory records a JavaScript failure without failing the Composer audit', function (): void {
    Queue::fake();
    $site = Site::factory()->create();
    Environment::factory()->create(['site_id' => $site->id]);
    $provisioner = dependencyInventoryProvisioner([], success: false);

    (new SecurityUpdateCheckJob($site))->handle(app(PilotSecurityService::class), $provisioner);

    $audit = $site->securityAudits()->firstOrFail();
    expect($audit->status)->toBe('secure')
        ->and($audit->javascript_result)->toBeNull()
        ->and($audit->javascript_failure)->toContain('No such container');
});

test('security page shows JavaScript advisories and end-of-life warnings', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');
    $site = Site::factory()->create(['user_id' => $user->id, 'drupal_version' => '11']);
    Environment::factory()->create(['site_id' => $site->id, 'runtime_versions' => [
        'php' => '8.2.29', 'drupal' => '10.6.1', 'node' => '22.12.0', 'database' => '11.8.3-MariaDB',
    ], 'runtime_versions_checked_at' => now()]);
    Environment::factory()->create(['site_id' => $site->id, 'type' => 'staging', 'name' => 'staging', 'slug' => 'staging', 'php_version' => '8.4']);
    $audit = app(PilotSecurityService::class)->recordAudit($site, 'abc', ['advisories' => []]);
    $audit->update(['javascript_result' => ['lockfiles' => ['web/themes/custom/acme/package-lock.json'], 'packages' => 412, 'advisories' => [[
        'package' => 'lodash', 'version' => '4.17.20', 'advisory_id' => '1', 'title' => 'Command Injection in lodash', 'severity' => 'high',
        'vulnerable_versions' => '<4.17.21', 'url' => 'https://github.com/advisories/GHSA-35jh-r3h4-6jhm', 'lockfiles' => ['web/themes/custom/acme/package-lock.json'],
    ]], 'checked_at' => now()->toIso8601String()]]);

    $this->actingAs($user)->get(route('security-updates.index', $site->slug))
        ->assertOk()
        ->assertSee('data-javascript-advisory="lodash"', false)
        ->assertSee('Command Injection in lodash')
        ->assertSee('data-end-of-life-attention', false)
        ->assertSee('data-end-of-life-check="drupal:end_of_life"', false)
        ->assertSee('data-end-of-life-check="php:ending_soon"', false)
        ->assertSee('Ended 11 Dec 2026')
        ->assertSee('data-end-of-life-environment="staging"', false)
        ->assertSee('Configured versions, not checked yet');
});

test('the inventory script reads runtime versions and custom lockfiles but skips node_modules', function (): void {
    $root = sys_get_temp_dir() . '/lifna-inventory-' . uniqid();
    mkdir("{$root}/web/core/lib", 0777, true);
    mkdir("{$root}/web/themes/custom/acme/node_modules/dep", 0777, true);
    mkdir("{$root}/web/themes/contrib/olivero", 0777, true);
    file_put_contents("{$root}/web/core/lib/Drupal.php", "<?php class Drupal { const VERSION = '11.3.2'; }");
    file_put_contents("{$root}/web/themes/custom/acme/package-lock.json", '{"lockfileVersion":3}');
    file_put_contents("{$root}/web/themes/custom/acme/node_modules/dep/package-lock.json", '{}');
    file_put_contents("{$root}/web/themes/contrib/olivero/yarn.lock", '');
    file_put_contents("{$root}/yarn.lock", '# yarn lockfile v1');
    $script = preg_replace('/^<\?php\s*/', '', file_get_contents(resource_path('scripts/dependency-inventory.php')));

    $process = new Process([PHP_BINARY, '-r', $script], $root);
    $process->run();
    $output = json_decode($process->getOutput(), true);
    $lockfiles = json_decode(gzdecode(base64_decode((string) $output['lockfiles'])), true);

    expect($output['php'])->toBe(PHP_VERSION)
        ->and($output['drupal'])->toBe('11.3.2')
        ->and(array_keys($lockfiles))->toBe(['web/themes/custom/acme/package-lock.json', 'yarn.lock']);
});

function javascriptFixProvisioner(string $lockAfterFix, string $lockfile = 'web/themes/custom/acme/package-lock.json', bool $berry = false, ?string $lockAfterPin = null, ?bool $buildPasses = null): SiteProvisioningService
{
    return new class($lockAfterFix, $lockfile, $berry, $lockAfterPin, $buildPasses) extends MockSiteProvisioningService
    {
        public array $buildCommands = [];

        public array $gitCommands = [];

        private bool $pinned = false;

        public function __construct(private readonly string $lockAfterFix, private readonly string $lockfile, private readonly bool $berry, private readonly ?string $lockAfterPin, private readonly ?bool $buildPasses) {}

        public function createEnvironment(Site $site, Environment $env): bool
        {
            $env->update(['status' => 'active', 'health_ok' => true]);

            return true;
        }

        public function collectDependencyInventory(Environment $env): array
        {
            return ['success' => true, 'output' => json_encode([
                'php' => '8.4.1', 'drupal' => '11.3.2', 'node' => '22.12.0', 'database' => '11.8.3-MariaDB',
                'lockfiles' => base64_encode(gzencode(json_encode([$this->lockfile => $this->pinned ? (string) $this->lockAfterPin : $this->lockAfterFix]))),
            ]), 'exit_code' => 0, 'error_output' => ''];
        }

        public function runBuildCommand(Environment $env, string $command): array
        {
            $this->buildCommands[] = $command;
            if (str_starts_with($command, 'grep -q "^__metadata:"')) {
                return ['success' => $this->berry, 'output' => '', 'exit_code' => $this->berry ? 0 : 1];
            }
            if (str_contains($command, 'package.json overrides') || str_contains($command, 'package.json resolutions')) {
                $this->pinned = $this->lockAfterPin !== null;
            }
            if (str_contains($command, 'scripts->build')) {
                return ['success' => $this->buildPasses !== null, 'output' => '', 'exit_code' => $this->buildPasses !== null ? 0 : 1];
            }
            if (str_contains($command, 'run build')) {
                return ['success' => (bool) $this->buildPasses, 'output' => $this->buildPasses ? 'built' : "Error: Cannot find module 'glob/sync'", 'exit_code' => $this->buildPasses ? 0 : 1];
            }
            if (str_contains($command, 'FROM {config}')) {
                return ['success' => true, 'output' => sha1('x') . '  system.site', 'exit_code' => 0];
            }
            if (str_starts_with($command, 'vendor/bin/drush updatedb:status')) {
                return ['success' => true, 'output' => '[success] No database updates required.', 'exit_code' => 0];
            }

            return ['success' => true, 'output' => 'ok', 'exit_code' => 0];
        }

        public function runGitCommand(Environment $env, array $args): array
        {
            $this->gitCommands[] = $args;

            return match (true) {
                $args === ['branch', '--show-current'] => ['success' => true, 'output' => $env->branch, 'exit_code' => 0],
                ($args[0] ?? null) === 'status' => ['success' => true, 'output' => " M {$this->lockfile}\n" . ($this->pinned ? ' M ' . dirname($this->lockfile) . "/package.json\n" : ''), 'exit_code' => 0],
                $args === ['diff', '--cached', '--name-status'] => ['success' => true, 'output' => "M\t{$this->lockfile}", 'exit_code' => 0],
                ($args[0] ?? null) === 'rev-parse' => ['success' => true, 'output' => 'js-sha', 'exit_code' => 0],
                ($args[0] ?? null) === 'diff' => ['success' => true, 'output' => "M\t{$this->lockfile}", 'exit_code' => 0],
                default => ['success' => true, 'output' => 'git ' . implode(' ', $args), 'exit_code' => 0],
            };
        }
    };
}

function javascriptRepositoryProvider(): App\Services\Repositories\RepositoryProvider
{
    return new class implements App\Services\Repositories\RepositoryProvider
    {
        public function name(): string
        {
            return 'fake';
        }

        public function branchExists(Site $site, string $branch): bool
        {
            return true;
        }

        public function createBranch(Site $site, string $branch, string $from): void {}

        public function openReview(PilotTask $task): ?array
        {
            return null;
        }

        public function checks(PilotTask $task): array
        {
            return [];
        }
    };
}

function javascriptAdvisory(string $lockfile = 'web/themes/custom/acme/package-lock.json'): array
{
    return [
        'package' => 'lodash', 'version' => '4.17.20', 'advisory_id' => '1106913', 'title' => 'Command Injection in lodash', 'severity' => 'high',
        'vulnerable_versions' => '<4.17.21', 'url' => 'https://github.com/advisories/GHSA-35jh-r3h4-6jhm', 'lockfiles' => [$lockfile],
    ];
}

function runJavaScriptFix(PilotTask $task, SiteProvisioningService $provisioner): void
{
    app()->instance(SiteProvisioningService::class, $provisioner);
    app()->instance(App\Services\Repositories\RepositoryProviderFactory::class, new class extends App\Services\Repositories\RepositoryProviderFactory
    {
        public function __construct() {}

        public function for(Site $site): App\Services\Repositories\RepositoryProvider
        {
            return javascriptRepositoryProvider();
        }
    });
    app(App\Jobs\PreparePilotSecurityUpdateJob::class, ['taskId' => $task->id])
        ->handle(app(App\Services\Repositories\RepositoryProviderFactory::class), $provisioner, app(App\Services\BackupService::class));
}

test('JavaScript advisories start one update run and later audits do not duplicate it', function (): void {
    Queue::fake();
    $site = Site::factory()->create();
    $audit = $site->securityAudits()->create(['status' => 'secure', 'started_at' => now(), 'completed_at' => now()]);
    $pilot = app(PilotSecurityService::class);

    $task = $pilot->recordJavaScriptFindings($site, $audit, [javascriptAdvisory()]);
    $again = $pilot->recordJavaScriptFindings($site, $audit, [javascriptAdvisory()]);

    $finding = $task?->advisoryFindings()->first();
    expect($task?->branch)->toBe('pilot/security/javascript-run-' . $audit->id)
        ->and($task?->fixesJavaScript())->toBeTrue()
        ->and($again)->toBeNull()
        ->and($finding?->ecosystem)->toBe('npm')
        ->and($finding?->advisory_id)->toBe('npm-1106913')
        ->and($finding?->lockfilePaths())->toBe(['web/themes/custom/acme/package-lock.json']);
    Queue::assertPushed(App\Jobs\PreparePilotSecurityUpdateJob::class, 1);
});

test('an update run fixes npm advisories, verifies them and commits only the lockfile', function (): void {
    Queue::fake();
    Notification::fake();
    Http::fake(['registry.npmjs.org/*' => Http::response(['lodash' => [['id' => 1106913, 'title' => 'Command Injection in lodash', 'severity' => 'high', 'vulnerable_versions' => '<4.17.21']]])]);
    $site = Site::factory()->create(['git_provider' => 'github']);
    Environment::factory()->create(['site_id' => $site->id]);
    $audit = $site->securityAudits()->create(['status' => 'secure', 'started_at' => now(), 'completed_at' => now()]);
    $task = app(PilotSecurityService::class)->recordJavaScriptFindings($site, $audit, [javascriptAdvisory()]);
    $provisioner = javascriptFixProvisioner(packageLockV3(['node_modules/lodash' => '4.17.21']));

    runJavaScriptFix($task, $provisioner);

    $task->refresh();
    expect($task->state)->toBe(App\Enums\PilotTaskState::ReadyForReview)
        ->and($provisioner->buildCommands)->toContain("cd 'web/themes/custom/acme' && npm audit fix --package-lock-only --ignore-scripts --no-fund 2>&1")
        ->and(collect($provisioner->buildCommands)->contains(fn (string $command): bool => str_starts_with($command, 'composer')))->toBeFalse()
        ->and($provisioner->gitCommands)->toContain(['add', '--', 'web/themes/custom/acme/package-lock.json'])
        ->and($task->advisoryFindings()->first()->fixed_version)->toBe('4.17.21')
        ->and($task->validations()->where('type', 'javascript_audit_resolved')->value('status'))->toBe('passed');
});

test('an npm advisory with no fixed release asks for review', function (): void {
    Queue::fake();
    Notification::fake();
    Http::fake(['registry.npmjs.org/*' => Http::response(['lodash' => [['id' => 1106913, 'title' => 'Command Injection in lodash', 'severity' => 'high', 'vulnerable_versions' => '<4.17.21']]])]);
    $site = Site::factory()->create(['git_provider' => 'github']);
    Environment::factory()->create(['site_id' => $site->id]);
    $audit = $site->securityAudits()->create(['status' => 'secure', 'started_at' => now(), 'completed_at' => now()]);
    $task = app(PilotSecurityService::class)->recordJavaScriptFindings($site, $audit, [javascriptAdvisory()]);
    $provisioner = javascriptFixProvisioner(packageLockV3(['node_modules/lodash' => '4.17.20']));

    runJavaScriptFix($task, $provisioner);

    $task->refresh();
    expect($task->state)->toBe(App\Enums\PilotTaskState::NeedsReview)
        ->and($task->events()->latest('id')->value('message'))->toContain('could not fix lodash')
        ->and(collect($provisioner->gitCommands)->contains(fn (array $args): bool => ($args[0] ?? null) === 'commit'))->toBeFalse();
});

function fakeCssWhatRegistry(): void
{
    Http::fake([
        'registry.npmjs.org/-/npm/*' => Http::response(['css-what' => [['id' => 2000001, 'title' => 'Deep selector ASTs exhaust the call stack', 'severity' => 'medium', 'vulnerable_versions' => '<7.0.2']]]),
        'registry.npmjs.org/css-what' => Http::response(['name' => 'css-what', 'versions' => [
            '6.1.0' => [], '6.2.2' => [], '7.0.0-rc.1' => [], '7.0.1' => ['deprecated' => 'broken release'], '7.0.2' => [], '8.0.0' => [],
        ]]),
    ]);
}

function cssWhatRun(?bool $buildPasses): array
{
    Queue::fake();
    Notification::fake();
    fakeCssWhatRegistry();
    $site = Site::factory()->create(['git_provider' => 'github']);
    Environment::factory()->create(['site_id' => $site->id]);
    $audit = $site->securityAudits()->create(['status' => 'secure', 'started_at' => now(), 'completed_at' => now()]);
    $task = app(PilotSecurityService::class)->recordJavaScriptFindings($site, $audit, [[
        'package' => 'css-what', 'version' => '6.1.0', 'advisory_id' => '2000001', 'title' => 'Deep selector ASTs exhaust the call stack', 'severity' => 'medium',
        'vulnerable_versions' => '<7.0.2', 'url' => 'https://github.com/advisories/GHSA-0000-0000-0000', 'lockfiles' => ['web/themes/custom/acme/package-lock.json'],
    ]]);
    $provisioner = javascriptFixProvisioner(
        packageLockV3(['node_modules/css-what' => '6.1.0']),
        lockAfterPin: packageLockV3(['node_modules/css-what' => '7.0.2']),
        buildPasses: $buildPasses,
    );

    runJavaScriptFix($task, $provisioner);

    return [$task->refresh(), $provisioner];
}

test('a transitive advisory with no in-range fix is pinned to the first fixed release and the theme build is checked', function (): void {
    [$task, $provisioner] = cssWhatRun(buildPasses: true);

    $pin = collect($provisioner->buildCommands)->first(fn (string $command): bool => str_contains($command, 'package.json overrides'));
    expect($task->state)->toBe(App\Enums\PilotTaskState::ReadyForReview)
        ->and($pin)->toContain("'css-what=^7.0.2'")
        ->and($pin)->toContain('npm install --package-lock-only --ignore-scripts')
        ->and($provisioner->buildCommands)->toContain("cd 'web/themes/custom/acme' && npm ci --ignore-scripts --no-audit --no-fund 2>&1 && npm run build 2>&1")
        ->and($provisioner->gitCommands)->toContain(['add', '--', 'web/themes/custom/acme/package-lock.json', 'web/themes/custom/acme/package.json'])
        ->and($task->majorUpgrades())->toBe(['css-what: 6.1.0 → ^7.0.2 (npm override in web/themes/custom/acme/package.json)'])
        ->and($task->validations()->where('type', 'javascript_build')->value('status'))->toBe('passed')
        ->and($task->validations()->where('type', 'javascript_audit_resolved')->value('status'))->toBe('passed')
        ->and($task->advisoryFindings()->first()->fixed_version)->toBe('7.0.2')
        ->and($task->events()->where('type', 'auto_merge_skipped')->exists())->toBeTrue();
});

test('a pinned major that breaks the theme build asks for review without opening a pull request', function (): void {
    [$task, $provisioner] = cssWhatRun(buildPasses: false);

    expect($task->state)->toBe(App\Enums\PilotTaskState::NeedsReview)
        ->and($task->events()->latest('id')->value('message'))->toContain('the build script failed')
        ->and($task->events()->latest('id')->value('message'))->toContain("Cannot find module 'glob/sync'")
        ->and(collect($provisioner->gitCommands)->contains(fn (array $args): bool => ($args[0] ?? null) === 'commit'))->toBeFalse();
});

test('a pinned major with no build script still goes to review', function (): void {
    [$task] = cssWhatRun(buildPasses: null);

    expect($task->state)->toBe(App\Enums\PilotTaskState::ReadyForReview)
        ->and($task->validations()->where('type', 'javascript_build')->exists())->toBeFalse()
        ->and($task->events()->where('type', 'major_upgrade')->value('message'))->toContain('there is no build script');
});

test('Yarn lockfiles are pinned with a resolution', function (bool $berry, string $expected): void {
    fakeCssWhatRegistry();
    $site = Site::factory()->create();
    $environment = Environment::factory()->create(['site_id' => $site->id]);
    $audit = $site->securityAudits()->create(['status' => 'secure', 'started_at' => now(), 'completed_at' => now()]);
    $finding = App\Models\SecurityFinding::create([
        'site_id' => $site->id, 'security_audit_id' => $audit->id, 'package' => 'css-what', 'ecosystem' => 'npm', 'lockfiles' => ['web/themes/custom/acme/yarn.lock'],
        'advisory_id' => 'npm-2000001', 'installed_version' => '6.1.0', 'status' => 'actionable', 'detected_at' => now(),
    ]);
    $provisioner = javascriptFixProvisioner('', 'web/themes/custom/acme/yarn.lock', $berry);
    $fixer = app()->make(App\Services\JavaScriptSecurityFixer::class, ['provisioner' => $provisioner]);

    $result = $fixer->pin($environment, collect([$finding]), ['advisories' => [['package' => 'css-what', 'version' => '6.1.0', 'vulnerable_versions' => '<7.0.2']]]);

    expect($result['pins'])->toBe(['css-what: 6.1.0 → ^7.0.2 (Yarn resolution in web/themes/custom/acme/package.json)'])
        ->and(end($provisioner->buildCommands))->toContain("package.json resolutions 'css-what=^7.0.2'")
        ->and(end($provisioner->buildCommands))->toContain($expected);
})->with([
    'Yarn 2+' => [true, 'yarn install --mode=update-lockfile'],
    'Yarn 1' => [false, "yarn.lock 'css-what' && npx --yes yarn@1.22.22 install --ignore-scripts"],
]);

test('the package.json pin script raises direct dependencies and overrides transitive ones', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'pkg');
    file_put_contents($file, "{\n    \"name\": \"acme\",\n    \"dependencies\": {},\n    \"devDependencies\": {\n        \"glob\": \"^7.2.0\"\n    }\n}\n");
    $script = preg_replace('/^<\?php\s*/', '', file_get_contents(resource_path('scripts/package-json-pin.php')));

    (new Process([PHP_BINARY, '-r', $script, $file, 'overrides', 'glob=^14.0.6', '@acme/css-what=^7.0.2']))->mustRun();

    expect(file_get_contents($file))->toBe("{\n    \"name\": \"acme\",\n    \"dependencies\": {},\n    \"devDependencies\": {\n        \"glob\": \"^14.0.6\"\n    },\n    \"overrides\": {\n        \"@acme/css-what\": \"^7.0.2\"\n    }\n}\n");
});

test('Yarn lockfiles are fixed with the matching Yarn command', function (bool $berry, string $expected): void {
    $site = Site::factory()->create();
    $environment = Environment::factory()->create(['site_id' => $site->id]);
    $audit = $site->securityAudits()->create(['status' => 'secure', 'started_at' => now(), 'completed_at' => now()]);
    $finding = App\Models\SecurityFinding::create([
        'site_id' => $site->id, 'security_audit_id' => $audit->id, 'package' => 'lodash', 'ecosystem' => 'npm', 'lockfiles' => ['web/themes/custom/acme/yarn.lock'],
        'advisory_id' => 'npm-1', 'installed_version' => '4.17.20', 'status' => 'actionable', 'detected_at' => now(),
    ]);
    $provisioner = javascriptFixProvisioner('', 'web/themes/custom/acme/yarn.lock', $berry);
    $fixer = app()->make(App\Services\JavaScriptSecurityFixer::class, ['provisioner' => $provisioner]);

    $result = $fixer->fix($environment, collect([$finding]));

    expect($result['committable'])->toBe(['web/themes/custom/acme/yarn.lock', 'web/themes/custom/acme/package.json'])
        ->and(end($provisioner->buildCommands))->toContain($expected);
})->with([
    'Yarn 2+' => [true, "yarn up -R 'lodash' --mode=update-lockfile"],
    'Yarn 1' => [false, 'npx --yes yarn@1.22.22 install --ignore-scripts'],
]);

test('the Yarn 1 forget script drops only the named packages', function (): void {
    $file = tempnam(sys_get_temp_dir(), 'yarn');
    file_put_contents($file, "# yarn lockfile v1\n\n\n\"@babel/core@^7.0.0\":\n  version \"7.0.0\"\n\nlodash@^4.17.0, lodash@^4.17.15:\n  version \"4.17.20\"\n  resolved \"x\"\n\nminimist@^1.2.0:\n  version \"1.2.5\"\n");
    $script = preg_replace('/^<\?php\s*/', '', file_get_contents(resource_path('scripts/yarn-lock-forget.php')));

    (new Process([PHP_BINARY, '-r', $script, $file, 'lodash']))->mustRun();

    expect(file_get_contents($file))->toBe("# yarn lockfile v1\n\n\n\"@babel/core@^7.0.0\":\n  version \"7.0.0\"\n\nminimist@^1.2.0:\n  version \"1.2.5\"\n");
});

test('the security page opens with a summary of advisories, fixes and the last audit', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create(['slug' => 'atlas', 'pilot_security_updates_enabled' => true]);

    $this->actingAs($user)->get(route('security-updates.index', $site->slug))
        ->assertOk()
        ->assertSee('data-security-summary', false)
        ->assertSeeInOrder(['Outstanding vulnerabilities', 'Fixes waiting for you', 'Updates in progress', 'Last audit', 'Not yet', 'runs every night']);
});
