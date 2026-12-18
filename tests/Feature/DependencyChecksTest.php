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
