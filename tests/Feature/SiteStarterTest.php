<?php

use App\Jobs\ProvisionSiteJob;
use App\Models\Site;
use App\Models\User;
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
        'php_version' => '8.3',
    ])->assertRedirect(route('sites.show', 'my-shop'));

    $site = Site::where('slug', 'my-shop')->first();

    expect($site->type)->toBe('new')
        ->and($site->drupal_package)->toBe('centarro/commerce-kickstart-project')
        ->and($site->php_version)->toBe('8.3')
        ->and($site->starter()['install_profile'])->toBe('commerce_kickstart');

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

    expect($site->starter()['install_profile'])->toBe($profile)
        ->and($site->starter()['version'])->toBe($version);
})->with([
    [null, 'drupal_cms_installer', '^2.1.0'],
    ['drupal/cms', 'drupal_cms_installer', '^2.1.0'],
    ['drupal/recommended-project', 'standard', ''],
    ['centarro/commerce-kickstart-project', 'commerce_kickstart', '^5.2'],
]);

test('real provisioner passes the starter profile and version to the runner', function (): void {
    $source = file_get_contents(app_path('Services/RealSiteProvisioningService.php'));

    expect($source)
        ->toContain("'LIFNA_DRUPAL_PACKAGE=' . \$site->starterPackage()")
        ->toContain("'LIFNA_DRUPAL_VERSION=' . (\$site->starter()['version'] ?? '')")
        ->toContain("'LIFNA_INSTALL_PROFILE=' . (\$site->starter()['install_profile'] ?? 'standard')");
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
    'drupal core is not pinned to the cms version' => [['LIFNA_DRUPAL_PACKAGE' => 'drupal/recommended-project'], 'drupal/recommended-project', 'standard'],
    'commerce kickstart' => [['LIFNA_DRUPAL_PACKAGE' => 'centarro/commerce-kickstart-project'], 'centarro/commerce-kickstart-project:^5.2', 'commerce_kickstart'],
    'explicit version and profile win' => [
        ['LIFNA_DRUPAL_PACKAGE' => 'centarro/commerce-kickstart-project', 'LIFNA_DRUPAL_VERSION' => '^5.3', 'LIFNA_INSTALL_PROFILE' => 'custom'],
        'centarro/commerce-kickstart-project:^5.3',
        'custom',
    ],
    'empty version means unpinned' => [['LIFNA_DRUPAL_PACKAGE' => 'drupal/cms', 'LIFNA_DRUPAL_VERSION' => ''], 'drupal/cms', 'drupal_cms_installer'],
]);
