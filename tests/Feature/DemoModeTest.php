<?php

use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Services\Demo\DemoIsolation;
use App\Services\Demo\DemoMode;
use App\Services\MockSiteProvisioningService;
use App\Services\SiteProvisioningService;
use App\Services\TwoFactorAuthentication;
use Illuminate\Support\Facades\Hash;

function asProduction(): void
{
    app()->instance('env', 'production');
}

afterEach(function (): void {
    app()->instance('env', 'testing');
});

test('demo mode is never on in production, whatever the setting says', function (): void {
    config(['lifna.demo.enabled' => true]);
    expect(DemoMode::enabled())->toBeTrue();

    asProduction();

    expect(DemoMode::enabled())->toBeFalse()
        ->and(DemoMode::refusal())->toContain('production');
});

test('the deploy command does nothing, successfully, when demo mode is off', function (): void {
    config(['lifna.demo.enabled' => false]);

    $this->artisan('lifna:demo:seed', ['--if-enabled' => true])
        ->expectsOutputToContain('Demo data skipped')
        ->assertSuccessful();
    $this->artisan('lifna:demo:seed')->assertFailed();

    expect(User::query()->count())->toBe(0);
});

test('the deploy command never seeds production', function (): void {
    config(['lifna.demo.enabled' => true]);
    asProduction();

    $this->artisan('lifna:demo:seed', ['--if-enabled' => true])
        ->expectsOutputToContain('never seeded or reset in production')
        ->assertSuccessful();

    expect(User::query()->count())->toBe(0)->and(Site::query()->count())->toBe(0);
});

test('the first deploy seeds every role and the example sites, and later deploys keep what testers changed', function (): void {
    config(['lifna.demo.enabled' => true, 'lifna.demo.password' => 'a-shared-demo-password-for-tests']);

    $this->artisan('lifna:demo:seed', ['--if-enabled' => true])
        ->expectsOutputToContain('Demo data added')
        ->assertSuccessful();

    $owner = User::query()->where('email', DemoMode::email('owner'))->firstOrFail();
    expect(Hash::check('a-shared-demo-password-for-tests', $owner->password))->toBeTrue()
        ->and(User::query()->where('email', DemoMode::email('admin'))->exists())->toBeTrue()
        ->and(User::query()->where('email', DemoMode::email('support'))->firstOrFail()->hasRole('admin'))->toBeTrue()
        ->and(Site::query()->pluck('slug')->all())->toContain('kestrel-ceramics', 'fernhill-dental', 'saltmarsh-arts', 'driftwood-surf-school', 'upland-rambles')
        ->and(Server::query()->where('pool', 'shared')->exists())->toBeTrue();

    Site::query()->where('slug', 'bramble-and-loaf')->update(['name' => 'Renamed by a tester']);

    $this->artisan('lifna:demo:seed', ['--if-enabled' => true])
        ->expectsOutputToContain('already here')
        ->assertSuccessful();

    expect(Site::query()->where('slug', 'bramble-and-loaf')->value('name'))->toBe('Renamed by a tester')
        ->and(User::query()->where('email', DemoMode::email('owner'))->count())->toBe(1);
});

test('demo data is not mixed into an install that already has accounts', function (): void {
    config(['lifna.demo.enabled' => true]);
    User::factory()->create();

    $this->artisan('lifna:demo:seed', ['--if-enabled' => true])->assertFailed();

    expect(Site::query()->count())->toBe(0);
});

test('a shared password that is too short is reported, not ignored in silence', function (): void {
    config(['lifna.demo.enabled' => true, 'lifna.demo.password' => 'too-short']);

    $this->artisan('lifna:demo:seed')
        ->expectsOutputToContain('LIFNA_DEMO_PASSWORD was not used, because it is shorter than 16 characters.')
        ->assertSuccessful();

    expect(Hash::check('too-short', User::query()->where('email', DemoMode::email('owner'))->firstOrFail()->password))->toBeFalse();
});

test('without a shared password each account gets its own, shown once', function (): void {
    config(['lifna.demo.enabled' => true, 'lifna.demo.password' => null]);

    $this->artisan('lifna:demo:seed')
        ->expectsOutputToContain('shown once')
        ->assertSuccessful();

    $hashes = User::query()->pluck('password')->unique();
    expect($hashes->count())->toBe(User::query()->count());
});

test('the demo owner sees the team sites after signing in', function (): void {
    config(['lifna.demo.enabled' => true, 'lifna.two_factor.required' => false, 'lifna.demo.password' => 'a-shared-demo-password-for-tests']);
    $this->artisan('lifna:demo:seed')->assertSuccessful();
    DemoIsolation::apply();

    $this->post(route('login.post'), ['email' => DemoMode::email('owner'), 'password' => 'a-shared-demo-password-for-tests'])->assertRedirect(route('sites.index'));

    $this->get(route('sites.index'))->assertOk()->assertSee('Kestrel Ceramics')->assertSee('Fernhill Dental');
});

test('reset refuses in production and when demo mode is off', function (): void {
    config(['lifna.demo.enabled' => false]);
    $this->artisan('lifna:demo:reset', ['--force' => true])->assertFailed();

    config(['lifna.demo.enabled' => true]);
    asProduction();
    $this->artisan('lifna:demo:reset', ['--force' => true])
        ->expectsOutputToContain('never seeded or reset in production')
        ->assertFailed();
});

test('reset asks for the host to be typed and changes nothing on a wrong answer', function (): void {
    config(['lifna.demo.enabled' => true, 'app.url' => 'https://preview.example.test']);
    $user = User::factory()->create();

    $this->artisan('lifna:demo:reset')
        ->expectsQuestion('Type preview.example.test to confirm', 'something else')
        ->expectsOutputToContain('Nothing changed')
        ->assertFailed();

    expect(User::query()->whereKey($user->id)->exists())->toBeTrue();
});

test('a demo install is not indexed and sends visitors to sign in', function (): void {
    config(['lifna.demo.enabled' => true]);

    $this->get(route('login'))->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');
    $this->get('/')->assertRedirect(route('login'));
    $this->get(route('docs.index'))->assertRedirect(route('login'));

    // Even on the public site's own host.
    config(['lifna.canonical_url' => config('app.url')]);
    expect($this->get(route('robots'))->assertOk()->getContent())->toBe("User-agent: *\nDisallow: /\n");
});

test('sign-up is closed on a demo install unless it is being tested', function (): void {
    config(['lifna.demo.enabled' => true, 'lifna.demo.registration' => false]);
    $this->get(route('register'))->assertRedirect(route('login'));

    config(['lifna.demo.registration' => true]);
    $this->get(route('register'))->assertOk();
});

test('an ordinary install is indexed as before and keeps sign-up open', function (): void {
    config(['lifna.demo.enabled' => false, 'lifna.canonical_url' => config('app.url')]);

    $this->get(route('login'))->assertOk()->assertHeaderMissing('X-Robots-Tag');
    $this->get(route('register'))->assertOk();
    expect($this->get(route('robots'))->assertOk()->getContent())->not->toContain("Disallow: /\n");
});

test('a demo install simulates provisioning and never reaches a real server', function (): void {
    config(['lifna.demo.enabled' => true, 'lifna.provisioning_driver' => 'real']);
    app()->forgetInstance(SiteProvisioningService::class);

    expect(app(SiteProvisioningService::class))->toBeInstanceOf(MockSiteProvisioningService::class);
});

test('demo isolation never sends mail, never charges a live card and queues work for after the response', function (): void {
    config(['cashier.secret' => 'sk_live_123', 'cashier.key' => 'pk_live_123', 'mail.default' => 'smtp']);

    DemoIsolation::apply();

    expect(config('mail.default'))->toBe('log')
        ->and(config('cashier.secret'))->toBeNull()
        ->and(config('queue.default'))->toBe('database')
        ->and(config('lifna.docker.enabled'))->toBeFalse();
});

test('the sign-in page offers no sign-up links while sign-up is closed', function (): void {
    config(['lifna.demo.enabled' => true, 'lifna.demo.registration' => false]);

    $this->get(route('login'))->assertOk()->assertDontSee('Create an account')->assertDontSee('register interest')->assertSee('test accounts');

    config(['lifna.demo.registration' => true]);
    $this->get(route('login'))->assertOk()->assertSee('Create an account');
});

test('a demo install does not force testers to set up an authenticator unless asked to', function (): void {
    $twoFactor = app(TwoFactorAuthentication::class);
    config(['lifna.two_factor.required' => true, 'lifna.demo.enabled' => true, 'lifna.demo.two_factor' => false]);
    expect($twoFactor->isRequired())->toBeFalse();

    config(['lifna.demo.two_factor' => true]);
    expect($twoFactor->isRequired())->toBeTrue();

    config(['lifna.demo.two_factor' => false]);
    asProduction();
    expect($twoFactor->isRequired())->toBeTrue();
});

test('seeded deployments are recorded as deploy actions, so environment activity lists them', function (): void {
    config(['lifna.demo.enabled' => true, 'lifna.demo.password' => 'a-shared-demo-password-for-tests']);
    $this->artisan('lifna:demo:seed', ['--if-enabled' => true])->assertSuccessful();

    $finished = App\Models\Deployment::query()->where('status', '!=', 'queued')->count();

    expect($finished)->toBeGreaterThan(0)
        ->and(App\Models\Action::query()->where('type', 'deploy')->count())->toBe($finished);
});

test('demo installs show monitoring with the example errors and response times', function (): void {
    config(['lifna.demo.enabled' => true, 'lifna.error_tracking.enabled' => false, 'lifna.performance.enabled' => false]);
    DemoIsolation::apply();

    expect(config('lifna.error_tracking.enabled'))->toBeTrue()->and(config('lifna.performance.enabled'))->toBeTrue();
});

test('opening a demo site that is still waiting for its installer leaves it waiting', function (): void {
    config(['lifna.demo.enabled' => true, 'lifna.demo.password' => 'a-shared-demo-password-for-tests']);
    $this->artisan('lifna:demo:seed', ['--if-enabled' => true])->assertSuccessful();
    Illuminate\Support\Facades\Queue::fake();

    $owner = User::query()->where('email', DemoMode::email('owner'))->firstOrFail();
    $site = Site::query()->where('slug', 'saltmarsh-arts')->firstOrFail();

    $this->actingAs($owner)->get(route('sites.show', $site->slug))->assertOk()->assertSee('Setup not finished');

    Illuminate\Support\Facades\Queue::assertNotPushed(App\Jobs\RefreshDrupalInstallStateJob::class);
});

test('demo usage adds up: the month record matches the daily counts, and a never-live site has no traffic', function (): void {
    config(['lifna.demo.enabled' => true, 'lifna.demo.password' => 'a-shared-demo-password-for-tests']);
    $this->artisan('lifna:demo:seed', ['--if-enabled' => true])->assertSuccessful();

    $kestrel = Site::where('slug', 'kestrel-ceramics')->firstOrFail();
    $monthDays = App\Models\SiteVisitorDay::where('site_id', $kestrel->id)->whereDate('date', '>=', now()->startOfMonth()->toDateString());
    $record = $kestrel->usageRecords()->where('period', now()->format('Y-m'))->firstOrFail();

    expect((int) $record->unique_visitors)->toBe((int) $monthDays->clone()->sum('unique_visitors'))
        ->and((int) $record->visits)->toBe((int) $monthDays->clone()->sum('page_views'));

    $juniper = Site::where('slug', 'juniper-lane')->firstOrFail();
    $report = app(App\Services\SiteUsageReport::class)->build($juniper, 30);

    expect($report['traffic']['visitors'])->toBeNull()
        ->and($report['deployments']['failed'])->toBe(1)
        ->and($report['storage']['total_bytes'])->toBeGreaterThan(0);
});

test('onboarding replay empties only the first-visit account', function (): void {
    config(['lifna.demo.enabled' => true, 'lifna.demo.password' => 'a-shared-demo-password-for-tests']);
    $this->artisan('lifna:demo:seed', ['--if-enabled' => true])->assertSuccessful();
    $new = User::where('email', DemoMode::email('new'))->firstOrFail();
    $server = Server::factory()->create(['user_id' => $new->id, 'status' => 'active']);
    Site::factory()->for($new)->create(['slug' => 'heron-yoga']);
    $others = Site::where('user_id', '!=', $new->id)->count();

    $this->artisan('lifna:demo:replay-onboarding')->assertSuccessful();

    expect(Site::where('user_id', $new->id)->count())->toBe(0)
        ->and(Site::where('user_id', '!=', $new->id)->count())->toBe($others)
        ->and($server->refresh()->status)->toBe('revoked');
});

test('onboarding replay refuses outside demo mode and in production', function (): void {
    config(['lifna.demo.enabled' => false]);
    $this->artisan('lifna:demo:replay-onboarding')->assertFailed();

    config(['lifna.demo.enabled' => true]);
    asProduction();
    $this->artisan('lifna:demo:replay-onboarding')->assertFailed();
});

test('a demo never reaches for a Pod to take a backup; the mock provisioner simulates it', function (): void {
    $server = Server::factory()->create(['provider' => 'hetzner']);
    $env = Environment::factory()->create(['server_id' => $server->id]);
    $pods = app(App\Services\PodBackupService::class);

    config(['lifna.demo.enabled' => false]);
    expect($pods->handles($env))->toBeTrue();

    config(['lifna.demo.enabled' => true]);
    expect($pods->handles($env))->toBeFalse()
        ->and($pods->blockerFor($env))->toBeNull();
});

test('the Logs pages show example lines in demo mode only', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create();
    $env = Environment::factory()->for($site)->create(['last_deploy_at' => now()]);
    $url = route('environments.drupal-logs', [$site->slug, $env->slug, 'fragment' => 1]);
    app()->instance(SiteProvisioningService::class, new MockSiteProvisioningService);

    config(['lifna.demo.enabled' => true]);
    $this->actingAs($user)->get($url)->assertOk()->assertSee('WishlistBlock')->assertDontSee('[MOCK]');
    $this->get($url . '&log=access')->assertSee('GET /shop')->assertSee('404');
    $this->get($url . '&log=error')->assertSee('PHP Fatal error');

    config(['lifna.demo.enabled' => false]);
    $this->get($url)->assertDontSee('WishlistBlock');
    $this->get($url . '&log=access')->assertDontSee('GET /shop');
});

test('the example sites cover every state an environment can be in', function (): void {
    config(['lifna.demo.enabled' => true, 'lifna.demo.password' => 'a-shared-demo-password-for-tests']);
    $this->artisan('lifna:demo:seed', ['--if-enabled' => true])->assertSuccessful();
    $states = Environment::query()->pluck('status')->unique();

    expect($states)->toContain('active', 'paused', 'deploying', 'provisioning')
        ->and(App\Models\Deployment::query()->pluck('status')->unique())->toContain('queued', 'running', 'success', 'failed')
        ->and(App\Models\Deployment::query()->where('status', 'running')->sole()->durationLabel())->toBe('Still running');
});
