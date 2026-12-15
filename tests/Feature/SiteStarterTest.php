<?php

use App\Jobs\ProvisionSiteJob;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use App\Services\RealSiteProvisioningService;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;
use Symfony\Component\Process\Process;

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
    $this->user = User::factory()->create(['account_type' => 'customer']);
    $this->user->assignRole('customer');
});

test('create page offers every configured starter plus GitHub import', function (): void {
    $this->actingAs($this->user)
        ->get(route('sites.create'))
        ->assertOk()
        ->assertSee('Choose a starting point')
        ->assertSee('Drupal CMS')
        ->assertSee('Commerce Kickstart')
        ->assertSee('Drupal core')
        ->assertSee('Import from GitHub')
        ->assertSee('value="centarro/commerce-kickstart-project"', false)
        ->assertSee('value="github"', false);
});

test('customer can start a site from Commerce Kickstart', function (): void {
    Queue::fake();

    $this->actingAs($this->user)->post(route('sites.store'), [
        'name' => 'My Shop',
        'slug' => 'my-shop',
        'starter' => 'centarro/commerce-kickstart-project',
        'php_version' => '8.5',
    ])->assertRedirect(route('sites.show', 'my-shop'));

    $site = Site::where('slug', 'my-shop')->first();

    expect($site->type)->toBe('new')
        ->and($site->drupal_package)->toBe('centarro/commerce-kickstart-project')
        ->and($site->php_version)->toBe('8.5')
        ->and($site->starterInstallProfile())->toBe('commerce_kickstart');

    Queue::assertPushed(ProvisionSiteJob::class);
});

test('GitHub starter routes through the import flow', function (): void {
    Queue::fake();

    $this->actingAs($this->user)->post(route('sites.store'), [
        'name' => 'Imported',
        'slug' => 'imported',
        'starter' => 'github',
        'github_repository' => 'example/drupal-site',
    ])->assertSessionHasErrors(['github_repository' => 'Connect GitHub before choosing a repository.']);

    expect(Site::where('slug', 'imported')->exists())->toBeFalse();
});

test('unknown starters are rejected', function (): void {
    Queue::fake();

    $this->actingAs($this->user)->post(route('sites.store'), [
        'name' => 'Nope',
        'slug' => 'nope',
        'starter' => 'acme/evil-project',
    ])->assertSessionHasErrors(['starter']);

    expect(Site::where('slug', 'nope')->exists())->toBeFalse();
});

test('site starter resolves install profile and version pin', function (?string $package, string $profile, string $version): void {
    $site = Site::factory()->make(['drupal_package' => $package]);

    expect($site->starterInstallProfile())->toBe($profile)
        ->and($site->starterVersion())->toBe($version);
})->with([
    [null, 'drupal_cms_installer', '^2.1.0'],
    ['drupal/cms', 'drupal_cms_installer', '^2.1.0'],
    ['drupal/recommended-project', 'standard', '^11'],
    ['centarro/commerce-kickstart-project', 'commerce_kickstart', '^5.2'],
]);

test('real provisioner passes the starter profile and version to the runner', function (): void {
    $site = Site::factory()->create();
    $env = Environment::factory()->for($site)->create();
    $vars = (new RealSiteProvisioningService)->runtimeSpec($site, $env)['env'];

    expect($vars['LIFNA_DRUPAL_PACKAGE'])->toBe($site->starterPackage())
        ->and($vars['LIFNA_DRUPAL_VERSION'])->toBe((string) $site->starterVersion())
        ->and($vars['LIFNA_INSTALL_PROFILE'])->toBe($site->starterInstallProfile());
});

test('runner entrypoint picks a create-project spec and profile per package', function (array $env, string $spec, string $profile): void {
    $entrypoint = file_get_contents(base_path('docker/drupal-runner/entrypoint.sh'));
    $start = strpos($entrypoint, 'PACKAGE="${LIFNA_DRUPAL_PACKAGE');
    $end = strpos($entrypoint, 'cd /var/www/html');
    $script = substr($entrypoint, $start, $end - $start) . "\necho \"\$PACKAGE_SPEC|\$INSTALL_PROFILE\"\n";

    $process = new Process(['bash', '-c', $script], null, $env);
    $process->mustRun();

    expect(trim($process->getOutput()))->toBe("{$spec}|{$profile}");
})->with([
    'drupal cms default' => [[], 'drupal/cms:^2.1.0', 'drupal_cms_installer'],
    'drupal core stays on drupal 11 until drush supports drupal 12' => [['LIFNA_DRUPAL_PACKAGE' => 'drupal/recommended-project'], 'drupal/recommended-project:^11', 'standard'],
    'commerce kickstart' => [['LIFNA_DRUPAL_PACKAGE' => 'centarro/commerce-kickstart-project'], 'centarro/commerce-kickstart-project:^5.2', 'commerce_kickstart'],
    'explicit version and profile win' => [
        ['LIFNA_DRUPAL_PACKAGE' => 'centarro/commerce-kickstart-project', 'LIFNA_DRUPAL_VERSION' => '^5.3', 'LIFNA_INSTALL_PROFILE' => 'custom'],
        'centarro/commerce-kickstart-project:^5.3',
        'custom',
    ],
    'empty version means unpinned' => [['LIFNA_DRUPAL_PACKAGE' => 'drupal/cms', 'LIFNA_DRUPAL_VERSION' => ''], 'drupal/cms', 'drupal_cms_installer'],
]);

function runScaffoldBlock(string $composerStub): array
{
    $entrypoint = file_get_contents(base_path('docker/drupal-runner/entrypoint.sh'));
    $start = strpos($entrypoint, '        rm -rf /tmp/drupal /tmp/lifna-scaffold.*');
    $end = strpos($entrypoint, '        # Drupal CMS and Commerce Kickstart ship drush');
    $root = sys_get_temp_dir() . '/lifna-scaffold-test-' . bin2hex(random_bytes(4));
    mkdir("{$root}/tmp/drupal", 0777, true);
    mkdir("{$root}/tmp/lifna-scaffold.stale", 0777, true);
    mkdir("{$root}/html", 0777, true);
    mkdir("{$root}/bin", 0777, true);
    file_put_contents("{$root}/tmp/drupal/leftover", 'x');

    file_put_contents("{$root}/bin/sudo", "#!/usr/bin/env bash\nshift 2\n[ \"\$1\" = \"-E\" ] && shift\nexec \"\$@\"\n");
    file_put_contents("{$root}/bin/chown", "#!/usr/bin/env bash\nexit 0\n");
    file_put_contents("{$root}/bin/composer", $composerStub);
    foreach (['sudo', 'chown', 'composer'] as $bin) {
        chmod("{$root}/bin/{$bin}", 0755);
    }

    $block = str_replace(['/tmp/', '/var/www/html/'], ["{$root}/tmp/", "{$root}/html/"], substr($entrypoint, $start, $end - $start));
    $process = new Process(['bash', '-c', "set -e\nPACKAGE_SPEC=centarro/commerce-kickstart-project:^5.2\n{$block}\necho SCAFFOLD_DONE"], null, [
        'PATH' => "{$root}/bin:" . getenv('PATH'),
        'CALLS' => "{$root}/calls.log",
    ]);
    $process->run();

    return [$root, $process];
}

test('runner scaffolds into a fresh directory and normalises bin-dir', function (): void {
    [$root, $process] = runScaffoldBlock(<<<'SH'
#!/usr/bin/env bash
echo "$*" >> "$CALLS"
[ "$1" = "install" ] && echo "cache-dir=${COMPOSER_CACHE_DIR:-unset}" >> "$CALLS"
dir="${!#}"
case "$1" in
  create-project) [ -e "$dir" ] && { echo "Project directory $dir is not empty"; exit 1; }; mkdir -p "$dir"; echo '{"config":{"bin-dir":"bin"}}' > "$dir/composer.json" ;;
  config) [ "$#" -eq 3 ] && echo bin || true ;;
  install) d="${@: -1}"; d="${d#--working-dir=}"; mkdir -p "$d/vendor"; touch "$d/vendor/autoload.php" ;;
esac
SH);

    $calls = file_get_contents("{$root}/calls.log");

    expect($process->getOutput())->toContain('SCAFFOLD_DONE')
        ->and(file_exists("{$root}/html/composer.json"))->toBeTrue()
        ->and(file_exists("{$root}/html/vendor/autoload.php"))->toBeTrue()
        ->and(is_dir("{$root}/tmp/drupal"))->toBeFalse()
        ->and(glob("{$root}/tmp/lifna-scaffold.*"))->toBe([])
        ->and($calls)->toContain('--no-install')
        ->and($calls)->toContain('bin-dir vendor/bin')
        ->and($calls)->toMatch('/^install .*--working-dir=/m')
        ->and($calls)->not->toMatch('/^install .*--no-cache/m')
        ->and($calls)->toMatch('#^cache-dir=.*/tmp/lifna-scaffold\.[^/]+/cache$#m');

    exec('rm -rf ' . escapeshellarg((string) $root));
});

test('runner reports the real composer error and leaves no scratch behind', function (): void {
    [$root, $process] = runScaffoldBlock(<<<'SH'
#!/usr/bin/env bash
echo "Your requirements could not be resolved to an installable set of packages."
exit 2
SH);

    expect($process->getExitCode())->toBe(1)
        ->and($process->getOutput())->toContain('Your requirements could not be resolved')
        ->and($process->getOutput())->toContain('[lifna] ERROR: composer create-project centarro/commerce-kickstart-project:^5.2 failed')
        ->and(glob("{$root}/tmp/lifna-scaffold.*"))->toBe([])
        ->and(file_exists("{$root}/html/composer.json"))->toBeFalse();

    exec('rm -rf ' . escapeshellarg((string) $root));
});
