<?php

use App\Models\Action;
use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Models\SiteDomain;
use App\Models\UsageRecord;
use App\Models\User;
use App\Services\SiteOverview;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

test('the plan lives on the settings page and the overview only says what the site is on', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create();

    $this->actingAs($user)
        ->get(route('sites.settings', $site->slug))
        ->assertOk()
        ->assertSee('id="plan"', false)
        ->assertSee('Live trial')
        ->assertSee('£25/mo')
        ->assertSee('after trial')
        ->assertSee('Activate Live plan')
        ->assertSee('Add card and activate — £25/mo')
        ->assertSee(route('sites.billing.activate', $site->slug), false)
        ->assertSee('data-site-delete', false);

    $this->actingAs($user)
        ->get(route('sites.show', $site->slug))
        ->assertOk()
        ->assertSee('Lifna’s server · Per-site trial')
        ->assertDontSee('data-plan-card', false)
        ->assertDontSee('Essentials')
        ->assertDontSee('Danger zone')
        ->assertDontSee('Site info')
        ->assertDontSee('Quick links');
});

test('live trial card shows days left, the trial end date and what live includes', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create([
        'billing_status' => 'free',
        'created_at' => now()->subDays(2),
        'trial_ends_at' => now()->addDays(10)->startOfDay()->addHours(12),
    ]);

    $this->actingAs($user)
        ->get(route('sites.settings', $site->slug))
        ->assertOk()
        ->assertSee('data-plan-card', false)
        ->assertSee('days left')
        ->assertSee('Trial ends ' . $site->trial_ends_at->format('j M Y'))
        ->assertSee('role="progressbar"', false)
        ->assertSeeInOrder(['Custom domains', 'Free SSL certificates', 'Paid add-ons', 'Production limits'])
        ->assertDontSee('Trial ended');
});

test('plan card says the trial has ended once it runs out', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create([
        'billing_status' => 'free',
        'created_at' => now()->subDays(90),
        'trial_ends_at' => now()->subDay(),
    ]);

    $this->actingAs($user)
        ->get(route('sites.settings', $site->slug))
        ->assertOk()
        ->assertSee('Activate Live')
        ->assertSee('Trial ended')
        ->assertDontSee('days left')
        ->assertDontSee('after trial')
        ->assertDontSee('aria-label="Trial used"', false);
});

test('the settings page hides the plan card when billing is disabled', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['billing_status' => 'exempt']);

    $this->actingAs($user)
        ->get(route('sites.settings', $site->slug))
        ->assertOk()
        ->assertDontSee('No billing plan')
        ->assertDontSee('Billing is disabled for this account.')
        ->assertDontSee('Live site plan')
        ->assertDontSee('billing active')
        ->assertDontSee('Activate Live plan');
});

test('github site overview links to the source repository', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create([
        'name' => 'Settle Railway',
        'slug' => 'settle-railway',
        'type' => 'github',
        'git_provider' => 'github',
        'git_remote_url' => 'https://github.com/acme/settle-railway.git',
    ]);

    $this->actingAs($user)
        ->get(route('sites.show', $site->slug))
        ->assertOk()
        ->assertSee('Repository')
        ->assertSee('href="https://github.com/acme/settle-railway"', false);
});

test('site repository url normalises github clone remotes', function (string $remoteUrl, ?string $repositoryUrl): void {
    $site = Site::factory()->make([
        'type' => 'github',
        'git_provider' => 'github',
        'git_remote_url' => $remoteUrl,
    ]);

    expect($site->git_repository_url)->toBe($repositoryUrl);
})->with([
    'https clone url' => ['https://github.com/acme/settle-railway.git', 'https://github.com/acme/settle-railway'],
    'https browser url' => ['https://github.com/acme/settle-railway', 'https://github.com/acme/settle-railway'],
    'https token clone url' => ['https://gho_token@github.com/acme/settle-railway.git', 'https://github.com/acme/settle-railway'],
    'ssh shorthand url' => ['git@github.com:acme/settle-railway.git', 'https://github.com/acme/settle-railway'],
    'ssh url' => ['ssh://git@github.com/acme/settle-railway.git', 'https://github.com/acme/settle-railway'],
    'non github url' => ['https://gitlab.com/acme/settle-railway.git', null],
]);

test('site overview shows pushed github commits that are waiting for manual deploy', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create([
        'name' => 'Settle Railway',
        'slug' => 'settle-railway',
        'type' => 'github',
        'git_provider' => 'github',
        'git_remote_url' => 'https://github.com/acme/settle-railway.git',
    ]);
    $env = Environment::factory()->for($site)->create([
        'name' => 'main',
        'slug' => 'main',
        'branch' => 'main',
        'deploy_mode' => 'manual',
    ]);

    Action::create([
        'site_id' => $site->id,
        'environment_id' => $env->id,
        'type' => 'code_push',
        'status' => 'success',
        'progress' => 100,
        'message' => 'feat: update homepage',
        'metadata' => [
            'provider' => 'github',
            'commit_hash' => 'abc123456789',
            'commit_url' => 'https://github.com/acme/settle-railway/commit/abc123456789',
            'deployment_status' => 'queued',
        ],
        'started_at' => now(),
        'finished_at' => now(),
        'duration_seconds' => 0,
    ]);

    // The overview's timeline names the push; the full detail sits on All activity, as designed.
    $this->actingAs($user)
        ->get(route('sites.show', $site->slug))
        ->assertOk()
        ->assertSee('Code pushed')
        ->assertSee('feat: update homepage')
        ->assertSee(route('actions.index', $site->slug), false);

    $this->actingAs($user)
        ->get(route('actions.index', $site->slug))
        ->assertOk()
        ->assertSee('Code pushed')
        ->assertSee('Code push')
        ->assertSee('Not deployed')
        ->assertSee('feat: update homepage')
        ->assertSee('lucide:github', false)
        ->assertSee('href="https://github.com/acme/settle-railway/commit/abc123456789"', false)
        ->assertSee('abc1234');
});

test('github site overview configures missing push webhook for existing sites', function (): void {
    config()->set('lifna.github.webhook_secret', 'github-webhook-secret');

    $user = User::factory()->create([
        'account_type' => 'customer',
        'github_id' => '12345',
        'github_username' => 'octocat',
        'github_connected_at' => now(),
    ]);
    $user->github_token = 'gho_user_token';
    $user->save();

    $site = Site::factory()->for($user)->create([
        'name' => 'Settle Railway',
        'slug' => 'settle-railway',
        'type' => 'github',
        'git_provider' => 'github',
        'git_remote_url' => 'https://github.com/acme/settle-railway.git',
        'git_token' => null,
        'github_webhook_checked_at' => null,
    ]);

    Environment::factory()->for($site)->create([
        'name' => 'main',
        'slug' => 'main',
        'branch' => 'main',
    ]);

    Http::fake([
        'https://api.github.com/repos/acme/settle-railway/hooks*' => Http::sequence()
            ->push([], 200)
            ->push(['id' => 123], 201),
        'https://api.github.com/repos/acme/settle-railway/branches*' => Http::response([
            ['name' => 'main'],
            ['name' => 'develop'],
        ]),
    ]);

    $this->actingAs($user)
        ->get(route('sites.environments', $site->slug))
        ->assertOk()
        ->assertSee('develop');

    expect($site->fresh()->github_webhook_checked_at)->not->toBeNull();

    Http::assertSent(fn ($request): bool => $request->method() === 'POST'
        && $request->url() === 'https://api.github.com/repos/acme/settle-railway/hooks'
        && $request['events'] === ['push', 'pull_request']
        && $request['config']['url'] === route('api.github.webhook')
        && $request['config']['secret'] === 'github-webhook-secret'
        && $request->hasHeader('Authorization', 'Bearer gho_user_token'));
});

test('site overview usage warning names the affected limit', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create();
    $limits = config('lifna.usage_limits');

    UsageRecord::create([
        'site_id' => $site->id,
        'period' => now()->format('Y-m'),
        'visits' => (int) ($limits['visits'] * 1.75),
        'unique_visitors' => (int) ($limits['visits'] * 0.80),
        'db_size_bytes' => 0,
        'files_size_bytes' => 0,
        'bandwidth_bytes' => 0,
        'visits_warning' => true,
        'over_limit' => false,
    ]);

    $this->actingAs($user)
        ->get(route('sites.show', $site->slug))
        ->assertOk()
        ->assertSee('This site is approaching its usage limits.')
        ->assertSee('Visitors 80% (16,000 / 20,000)')
        ->assertSee('View usage')
        ->assertSee(route('sites.usage', $site->slug), false);
});

test('site overview links domain management to settings', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create([
        'billing_status' => 'active',
        'slug' => 'atlas',
    ]);

    $this->actingAs($user)
        ->get(route('sites.show', $site->slug))
        ->assertOk()
        ->assertSee('Domains')
        ->assertSee(route('sites.domains', $site->slug), false)
        ->assertDontSee('Use a CNAME for www or another subdomain')
        ->assertDontSee('Add domain');
});

test('site overview shows configured default domain while dns is pending', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create([
        'billing_status' => 'active',
        'slug' => 'juniper-lane',
        'custom_domain' => 'www.juniper-lane.example',
        'custom_domain_verified' => false,
        'domain_status' => 'pending',
    ]);
    Environment::factory()->for($site)->create([
        'name' => 'main',
        'slug' => 'main',
        'type' => 'production',
        'branch' => 'master',
        'url' => 'https://juniper-lane.lifna.site',
        'server_path' => 'juniper-lane-main-data',
    ]);
    SiteDomain::factory()->for($site)->create([
        'domain' => 'www.juniper-lane.example',
        'is_primary' => true,
        'verified' => false,
        'domain_status' => 'pending',
        'ssl_status' => 'none',
    ]);

    $this->actingAs($user)
        ->get(route('sites.show', $site->slug))
        ->assertOk()
        ->assertSee('www.juniper-lane.example')
        ->assertDontSee('https://juniper-lane.lifna.site');
});

test('the domains page explains dns setup before adding a custom domain', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create([
        'billing_status' => 'active',
        'slug' => 'atlas',
        'email_use_platform_relay' => true,
        'relay_from_address' => 'info@juniperlane.example',
    ]);

    $this->actingAs($user)
        ->get(route('sites.domains', $site->slug))
        ->assertOk()
        ->assertSee('No domain of your own yet')
        ->assertSee('data-lifna-address', false)
        ->assertSee('Lifna address, included with the site')
        ->assertSee('atlas.' . config('lifna.domain'))
        ->assertSee('Lifna shows you the DNS record to add next')
        ->assertDontSee('data-dns-waiting', false)
        ->assertSee('Add domain');
});

test('the domains page shows pending custom domain dns target', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create([
        'billing_status' => 'active',
        'slug' => 'atlas',
    ]);
    SiteDomain::factory()->for($site)->create([
        'domain' => 'www.customer.test',
        'is_primary' => true,
        'domain_status' => 'pending',
        'ssl_status' => 'none',
        'check_error' => 'No DNS record found yet.',
        'last_checked_at' => now()->subMinutes(9),
    ]);

    $this->actingAs($user)
        ->get(route('sites.domains', $site->slug))
        ->assertOk()
        ->assertSee('data-domain-row="www.customer.test"', false)
        ->assertSee('Primary')
        ->assertSee('Waiting for DNS')
        ->assertSee('No DNS record found yet.')
        ->assertSee('Last checked')
        ->assertSee('Check now')
        ->assertSeeInOrder(['CNAME', 'data-copy-value="www"', 'data-copy-value="atlas.' . config('lifna.domain') . '"'], false)
        ->assertDontSee('data-root-domain-help', false)
        ->assertSee('Remove www.customer.test?');
});

test('site settings groups sections under tabs and keeps every section anchor', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['billing_status' => 'active']);

    $response = $this->actingAs($user)
        ->get(route('sites.settings', $site->slug))
        ->assertOk()
        ->assertSee('aria-label="Settings sections"', false)
        ->assertSeeInOrder(['General', 'Deployment', 'Runtime', 'Variables and secrets', 'Workers and jobs', 'Integrations', 'Access and security', 'Export and delete'])
        ->assertSee('Managed by Lifna')
        ->assertDontSee('Current state');

    foreach (['site-details', 'email', 'runtime', 'add-ons', 'security-updates', 'access', 'plan', 'export', 'delete'] as $section) {
        expect($response->getContent())->toContain('id="' . $section . '"');
    }

    $this->actingAs($user)
        ->get(route('sites.settings', [$site->slug, 'tab' => 'access']))
        ->assertOk()
        ->assertSee('data-settings-panel="access" class="max-w-4xl space-y-4"', false);
});

test('the domains page points custom domains at the pod hostname for a site on a pod', function (): void {
    config(['lifna.domain' => 'lifna.io', 'lifna.pod.domain' => 'lifna.site']);
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['billing_status' => 'active', 'slug' => 'atlas']);
    Environment::factory()->for($site)->create(['server_id' => Server::factory()->create()->id]);

    $this->actingAs($user)
        ->get(route('sites.domains', $site->slug))
        ->assertOk()
        ->assertSee('atlas.lifna.site')
        ->assertDontSee('atlas.lifna.io');
});

test('the domains page asks for dns on unverified domains and stops once all are verified', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['billing_status' => 'active', 'slug' => 'atlas']);
    $domain = SiteDomain::factory()->for($site)->create([
        'domain' => 'www.customer.test',
        'is_primary' => true,
        'domain_status' => 'pending',
    ]);

    $this->actingAs($user)
        ->get(route('sites.domains', $site->slug))
        ->assertOk()
        ->assertSee('Connect www.customer.test')
        ->assertSee('data-dns-waiting', false);

    $domain->update(['domain_status' => 'verified', 'verified' => true, 'ssl_status' => 'active']);

    $this->actingAs($user)
        ->get(route('sites.domains', $site->slug))
        ->assertOk()
        ->assertSee('Connected')
        ->assertDontSee('data-dns-waiting', false)
        ->assertDontSee('No domain of your own yet');
});

test('the domains page lets a verified secondary domain become primary and explains its redirect', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['billing_status' => 'active', 'slug' => 'atlas']);
    SiteDomain::factory()->for($site)->create(['domain' => 'www.customer.test', 'is_primary' => true, 'domain_status' => 'verified', 'verified' => true]);
    $other = SiteDomain::factory()->for($site)->create(['domain' => 'customer.test', 'is_primary' => false, 'domain_status' => 'verified', 'verified' => true]);

    $this->actingAs($user)
        ->get(route('sites.domains', $site->slug))
        ->assertOk()
        ->assertSee('Redirects to the primary domain')
        ->assertSee('Make primary')
        ->assertSee(route('sites.domains.primary', [$site->slug, $other->id]), false);
});

test('the cdn lives on the domains page and not in settings', function (): void {
    config(['lifna.bunny.api_key' => null]);
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create([
        'billing_status' => 'active',
        'slug' => 'atlas',
        'bunny_cdn_enabled' => true,
        'bunny_pull_zone_id' => 123,
        'bunny_cdn_hostname' => 'atlas.b-cdn.net',
    ]);

    $this->actingAs($user)
        ->get(route('sites.domains', $site->slug))
        ->assertOk()
        ->assertSee('data-cdn-card', false)
        ->assertSee('atlas.b-cdn.net')
        ->assertSee('Clear the cache')
        ->assertSee(route('sites.cdn.purge', $site->slug), false);

    $this->actingAs($user)
        ->get(route('sites.settings', $site->slug))
        ->assertOk()
        ->assertDontSee(route('sites.cdn.purge', $site->slug), false);
});

test('a free site is asked to activate live before adding a domain', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['billing_status' => 'free', 'slug' => 'atlas']);

    $this->actingAs($user)
        ->get(route('sites.domains', $site->slug))
        ->assertOk()
        ->assertSee('Activate Live before adding production domains.')
        ->assertDontSee('name="custom_domain"', false);
});

test('site settings shows allowed viewer ip examples as help text, not as field values', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['access_allowed_ips' => null]);

    $this->actingAs($user)
        ->get(route('sites.settings', $site->slug))
        ->assertOk()
        ->assertSee('Anyone can view the site.')
        ->assertDontSee('placeholder="203.0.113.10', false)
        ->assertSee('<code class="font-mono">203.0.113.10</code>', false);
});

test('site overview renders environments as a parent tree', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create();
    $production = Environment::factory()->for($site)->create([
        'name' => 'main',
        'slug' => 'main',
        'type' => 'production',
        'branch' => 'main',
        'url' => 'https://main.example.test',
    ]);
    $develop = Environment::factory()->for($site)->create([
        'name' => 'develop',
        'slug' => 'develop',
        'type' => 'development',
        'branch' => 'develop',
        'url' => 'https://develop.example.test',
        'source_environment_id' => $production->id,
    ]);
    Environment::factory()->for($site)->create([
        'name' => 'feature/tree',
        'slug' => 'feature-tree',
        'type' => 'preview',
        'branch' => 'feature/tree',
        'url' => 'https://feature-tree.example.test',
        'source_environment_id' => $develop->id,
    ]);

    $this->actingAs($user)
        ->get(route('sites.environments', $site->slug))
        ->assertOk()
        ->assertSee('data-environment-table', false)
        ->assertSee('2 of 5 test and preview environments in use.')
        ->assertSeeInOrder(['Production', 'Test', 'Preview: '])
        ->assertSee('main')
        ->assertSee('develop')
        ->assertSee('feature/tree')
        ->assertSee('Copied from')
        ->assertSee('Add environment')
        ->assertSee(route('environments.show', [$site->slug, 'develop']) . '#settings', false)
        ->assertSee(route('environments.show', [$site->slug, 'feature-tree']) . '#settings', false)
        ->assertDontSee('Promote to production')
        ->assertDontSee('Live environment');
});

test('site overview shows temporary pilot update environments without consuming test slots', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create();
    $production = Environment::factory()->for($site)->create([
        'name' => 'main',
        'slug' => 'main',
        'type' => 'production',
        'branch' => 'master',
        'url' => 'https://example.test',
    ]);
    Environment::factory()->for($site)->create([
        'name' => 'security-42',
        'slug' => 'security-42',
        'type' => 'update',
        'branch' => 'pilot/security/drupal-entity-sa-contrib-2026-113',
        'url' => 'https://security-42-example.lifna.test',
        'status' => 'provisioning',
        'source_environment_id' => $production->id,
    ]);

    $this->actingAs($user)
        ->get(route('sites.environments', $site->slug))
        ->assertOk()
        ->assertSee('data-environment-table', false)
        ->assertSee('0 of 5 test and preview environments in use.')
        ->assertSee('Security updates')
        ->assertSee('security-42')
        ->assertSee('pilot/security/drupal-entity-sa-contrib-2026-113')
        ->assertSee(route('environments.show', [$site->slug, 'security-42']), false);
});

test('github site overview renders inactive branches from github', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create([
        'name' => 'Settle Railway',
        'slug' => 'settle-railway',
        'type' => 'github',
        'git_provider' => 'github',
        'git_remote_url' => 'https://github.com/acme/settle-railway.git',
    ]);
    $site->git_token = 'gho_site_token';
    $site->save();

    Environment::factory()->for($site)->create([
        'name' => 'main',
        'slug' => 'main',
        'type' => 'production',
        'branch' => 'main',
    ]);
    Environment::factory()->for($site)->create([
        'name' => 'feature/active',
        'slug' => 'feature-active',
        'type' => 'preview',
        'branch' => 'feature/active',
    ]);

    Http::fake([
        'https://api.github.com/repos/acme/settle-railway/branches*' => Http::response([
            ['name' => 'main'],
            ['name' => 'develop'],
            ['name' => 'feature/active'],
            ['name' => 'feature/search'],
        ]),
    ]);

    $this->actingAs($user)
        ->get(route('sites.environments', $site->slug))
        ->assertOk()
        ->assertSeeInOrder(['Production', 'main', 'data-branch-row="develop"', 'aria-label="Create Test from develop"', 'data-branch-row="feature/search"', 'name="branch" value="feature/search"'], false)
        ->assertSee('action="' . route('environments.create-develop', $site->slug) . '"', false)
        ->assertSee('name="source"', false)
        ->assertSee(route('environments.create-preview', $site->slug), false);

    Http::assertSent(fn ($request): bool => str_starts_with((string) $request->url(), 'https://api.github.com/repos/acme/settle-railway/branches'));
});

test('github site overview can read branches from the connected user token', function (): void {
    $user = User::factory()->create([
        'account_type' => 'customer',
        'github_id' => '12345',
        'github_username' => 'octocat',
        'github_connected_at' => now(),
    ]);
    $user->github_token = 'gho_user_token';
    $user->save();

    $site = Site::factory()->for($user)->create([
        'name' => 'Settle Railway',
        'slug' => 'settle-railway',
        'type' => 'github',
        'git_provider' => 'github',
        'git_remote_url' => 'https://github.com/acme/settle-railway.git',
        'git_token' => null,
    ]);

    Environment::factory()->for($site)->create([
        'name' => 'main',
        'slug' => 'main',
        'type' => 'production',
        'branch' => 'main',
    ]);

    Http::fake([
        'https://api.github.com/repos/acme/settle-railway/branches*' => Http::response([
            ['name' => 'main'],
            ['name' => 'develop'],
            ['name' => 'feature/search'],
        ]),
    ]);

    $this->actingAs($user)
        ->get(route('sites.environments', $site->slug))
        ->assertOk()
        ->assertSee('develop')
        ->assertSee('feature/search')
        ->assertSee('name="branch" value="feature/search"', false);

    Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer gho_user_token'));
});

test('branches without an environment are listed with a way to create one, except those from security updates', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['type' => 'github', 'git_provider' => 'github', 'git_remote_url' => 'https://github.com/acme/site.git']);
    $site->git_token = 'gho_site_token';
    $site->save();
    Environment::factory()->for($site)->create(['slug' => 'main', 'type' => 'production', 'branch' => 'main']);
    Environment::factory()->for($site)->create(['slug' => 'develop', 'type' => 'development', 'branch' => 'develop']);
    Http::fake(['https://api.github.com/repos/acme/site/branches*' => Http::response(array_map(
        fn (string $name): array => ['name' => $name],
        ['main', 'develop', 'feature/search', 'pilot/security/rerun-1', 'pilot/security/rerun-2'],
    ))]);

    $html = (string) $this->actingAs($user)->get(route('sites.environments', $site->slug))
        ->assertOk()
        ->assertSee('aria-label="Create a preview of feature/search"', false)
        ->assertSee('2 branches left over from security updates are not listed.')
        ->assertDontSee('pilot/security/rerun-1')
        ->assertDontSee('data-add-test', false)
        ->getContent();

    // One for the branch's row and one for the picker, which offers only branches that can be used.
    expect(substr_count($html, 'action="' . route('environments.create-preview', $site->slug) . '"'))->toBe(2)
        ->and($html)->not->toMatch('/<button(?=[^>]*aria-label="Create)(?=[^>]*\sdisabled[\s=>])/');

    config(['lifna.max_preview_environments' => 1]);
    $full = (string) $this->actingAs($user)->get(route('sites.environments', $site->slug))
        ->assertOk()
        ->assertSee('Delete one from its settings to add another.')
        ->assertDontSee('data-add-preview', false)
        ->getContent();
    expect($full)->toMatch('/<button(?=[^>]*aria-label="Create a preview of feature\/search")(?=[^>]*\sdisabled[\s=>])/');
});

test('activating a branch respects existing environments and test slot limit', function (): void {
    Queue::fake();

    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create([
        'slug' => 'branch-activation',
        'type' => 'github',
        'git_provider' => 'github',
    ]);

    Environment::factory()->for($site)->create([
        'slug' => 'main',
        'type' => 'production',
        'branch' => 'main',
    ]);
    Environment::factory()->for($site)->create([
        'name' => 'feature/active',
        'slug' => 'feature-active',
        'type' => 'preview',
        'branch' => 'feature/active',
    ]);

    $this->actingAs($user)
        ->post(route('environments.create-preview', $site->slug), [
            'branch' => 'feature/active',
            'source' => 'main',
        ])
        ->assertSessionHasErrors(['branch']);

    $this->actingAs($user)
        ->post(route('environments.create-preview', $site->slug), [
            'branch' => 'feature/search',
            'source' => 'main',
        ])
        ->assertRedirect(route('environments.show', [$site->slug, 'feature-search']));

    expect($site->fresh()->preview_env_count)->toBe(1)
        ->and($site->environments()->where('branch', 'feature/search')->exists())->toBeTrue();

    for ($i = 1; $i <= 3; $i++) {
        Environment::factory()->for($site)->create([
            'name' => "feature/extra-{$i}",
            'slug' => "feature-extra-{$i}",
            'type' => 'preview',
            'branch' => "feature/extra-{$i}",
        ]);
    }

    expect($site->fresh()->testEnvironmentCount())->toBe(5);

    $this->actingAs($user)
        ->post(route('environments.create-preview', $site->slug), [
            'branch' => 'feature/overflow',
            'source' => 'main',
        ])
        ->assertSessionHasErrors(['error']);

    expect($site->environments()->where('branch', 'feature/overflow')->exists())->toBeFalse();
});

test('environment branch promotion endpoint is removed', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create();
    $develop = Environment::factory()->for($site)->create([
        'name' => 'develop',
        'slug' => 'develop',
        'type' => 'development',
    ]);

    $this->actingAs($user)
        ->post("/sites/{$site->slug}/environments/{$develop->slug}/promote")
        ->assertNotFound();
});

test('site overview reloads itself when provisioning completes', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $provisioning = Site::factory()->for($user)->create(['slug' => 'still-provisioning', 'status' => 'provisioning']);
    $active = Site::factory()->for($user)->create(['slug' => 'already-active', 'status' => 'active']);

    $this->actingAs($user)
        ->get(route('sites.show', $provisioning->slug))
        ->assertOk()
        ->assertSee('const reloadWhenProvisioned = true;', false)
        ->assertSee('if (releasedFromBanner || reloadWhenProvisioned) window.location.reload();', false);

    $this->actingAs($user)
        ->get(route('sites.show', $active->slug))
        ->assertOk()
        ->assertSee('const reloadWhenProvisioned = false;', false);
});

test('domains is a section of the site and no longer a settings card', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['billing_status' => 'active', 'slug' => 'atlas']);
    SiteDomain::factory()->for($site)->create(['domain' => 'www.customer.test', 'is_primary' => true, 'domain_status' => 'pending']);

    $this->actingAs($user)
        ->get(route('sites.domains', $site->slug))
        ->assertOk()
        ->assertSee('data-default-address', false)
        ->assertSee('Connect www.customer.test')
        ->assertSee('Add domain');

    $this->actingAs($user)
        ->get(route('sites.settings', $site->slug))
        ->assertOk()
        ->assertDontSee('Point your DNS here')
        ->assertSee(route('sites.domains', $site->slug), false);
});

test('the domains page is closed to people who cannot change the site', function (): void {
    $site = Site::factory()->create(['slug' => 'atlas']);

    $this->actingAs(User::factory()->create())->get(route('sites.domains', $site->slug))->assertForbidden();
});

test('environments is a section of the site and the overview only summarises it', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['billing_status' => 'active', 'slug' => 'atlas']);
    Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main', 'name' => 'main']);
    Environment::factory()->for($site)->create(['type' => 'development', 'slug' => 'develop', 'name' => 'develop']);

    $this->actingAs($user)
        ->get(route('sites.environments', $site->slug))
        ->assertOk()
        ->assertSee('data-environment-table', false)
        ->assertSee('develop');

    $this->actingAs($user)
        ->get(route('sites.show', $site->slug))
        ->assertOk()
        ->assertSee('data-site-environments', false)
        ->assertSee('Production')
        ->assertSee(route('sites.environments', $site->slug), false)
        ->assertDontSee('data-environment-table', false);
});

test('the environments page is closed to people outside the site', function (): void {
    $site = Site::factory()->create(['slug' => 'atlas']);

    $this->actingAs(User::factory()->create())->get(route('sites.environments', $site->slug))->assertForbidden();
});

test('the overview says how a site is hosted without server detail for shared sites', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['billing_status' => 'active', 'slug' => 'atlas']);

    $this->actingAs($user)
        ->get(route('sites.show', $site->slug))
        ->assertOk()
        ->assertSee('data-site-hosting', false)
        ->assertSee('This site runs on one of Lifna’s own servers. There is nothing here to set up.')
        ->assertDontSee('Figures are for the whole server');
});

test('a site that was never deployed offers no Visit Production button', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['status' => 'active']);
    Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main', 'drupal_installed_at' => now()]);
    App\Models\Deployment::create(['site_id' => $site->id, 'environment_id' => $site->productionEnvironment->id, 'branch' => 'main', 'status' => 'failed', 'trigger' => 'manual']);

    $this->actingAs($user)->get(route('sites.show', $site->slug))->assertOk()
        ->assertSee('Not live yet')
        ->assertDontSee('Visit Production');
});

test('a site on a pooled server handed to its owner is shown as on their server', function (): void {
    $user = User::factory()->create(['account_type' => 'customer']);
    $server = Server::factory()->create(['name' => 'pool-7', 'user_id' => $user->id, 'status' => 'active', 'pool' => 'shared']);
    $site = Site::factory()->for($user)->create(['hosting' => 'shared']);
    Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main', 'server_id' => $server->id]);

    expect($site->fresh()->ownServer()?->id)->toBe($server->id)
        ->and($site->fresh()->storageHardBlocked())->toBeFalse();
    $this->actingAs($user)->get(route('sites.show', $site->slug))->assertOk()
        ->assertSee('Your server · pool-7')
        ->assertSee('now in your account');
});

test('the overview is about the whole site and its buttons name Production', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create(['status' => 'active']);
    Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main', 'status' => 'active', 'health_ok' => true, 'drupal_installed_at' => now()]);
    Environment::factory()->for($site)->create(['type' => 'development', 'slug' => 'develop', 'status' => 'active']);

    // Someone who was on Test sees that it is only where they were.
    $this->actingAs($user)->get(route('sites.show', [$site->slug, 'env' => 'develop']))->assertOk()
        ->assertSee('Deploy to Production')->assertSee('across all its environments')->assertSee('Last on Test');
    $this->get(route('sites.backups', [$site->slug, 'env' => 'develop']))->assertOk()->assertDontSee('Last on Test');
});

test('a long address wraps after a dot and is still escaped', function (): void {
    $html = Illuminate\Support\Facades\Blade::render('<x-host-name :host="$host" />', ['host' => 'www.a<b>.example']);

    expect($html)->toContain('www.<wbr>a&lt;b&gt;.<wbr>example');
});

test('a failed cron run leaves the overview once a later run succeeds', function (): void {
    $env = Environment::factory()->create(['type' => 'production']);
    $cron = fn (string $status): Action => Action::create(['site_id' => $env->site_id, 'environment_id' => $env->id, 'type' => 'cron', 'status' => $status, 'message' => 'Cron']);
    $titles = fn (): array => array_column(app(SiteOverview::class)->recent($env->site), 'title');

    $cron('success');
    $cron('failed');
    $cron('cancelled');
    expect($titles())->toBe(['Cron run failed']);

    $elsewhere = Environment::factory()->for($env->site)->create(['slug' => 'develop', 'type' => 'development']);
    Action::create(['site_id' => $env->site_id, 'environment_id' => $elsewhere->id, 'type' => 'cron', 'status' => 'success', 'message' => 'Cron']);
    expect($titles())->toBe(['Cron run failed']);

    $cron('success');
    expect($titles())->toBe([]);
});
