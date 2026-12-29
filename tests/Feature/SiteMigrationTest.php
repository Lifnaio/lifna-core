<?php

declare(strict_types=1);

use App\Models\Action;
use App\Models\Environment;
use App\Models\ErrorIssue;
use App\Models\LocalAccessToken;
use App\Models\Site;
use App\Models\SiteDomain;
use App\Models\User;
use App\Services\LocalAccessTokenService;
use App\Services\SiteCardSummary;
use App\Services\SiteMigration;

/** @return array{User, Site, Environment} */
function movingSite(array $site = [], array $production = []): array
{
    $user = User::factory()->create();
    $moving = Site::factory()->for($user)->create($site + ['slug' => 'acme', 'name' => 'Acme', 'type' => 'github', 'status' => 'active', 'git_remote_url' => 'https://github.com/acme/site.git']);
    $env = Environment::factory()->for($moving)->create($production + ['type' => 'production', 'slug' => 'main', 'branch' => 'main', 'status' => 'active', 'drupal_installed_at' => null]);

    return [$user, $moving, $env];
}

function migrationStates(Site $site): array
{
    return array_column(app(SiteMigration::class)->steps($site->fresh()), 'state', 'key');
}

test('a site made from a repository says its database and files are missing, and links to where they are added', function (): void {
    [$user, $site] = movingSite();

    $this->actingAs($user)->get(route('sites.show', $site->slug))->assertOk()
        ->assertSee('data-site-need="bring-data"', false)
        ->assertSee('Database and files needed')
        ->assertSee(e(route('exports.create', [$site->slug, 'tab' => 'import', 'env' => 'main'])), false)
        ->assertSee('Moving this site to Lifna')
        // The empty-site installer isn't the next step for someone who has a site already.
        ->assertDontSee('Drupal setup not finished');
    $this->get(route('sites.migrate'))->assertOk()->assertSee('data-sites-moving', false)->assertSee('Next: add the database and files');
});

test('a new site from a starter is sent to the installer, not to an upload', function (): void {
    [$user, $site] = movingSite(['type' => 'new', 'git_remote_url' => null]);

    $this->actingAs($user)->get(route('sites.show', $site->slug))->assertOk()
        ->assertSee('data-site-need="installer"', false)
        ->assertDontSee('data-site-need="bring-data"', false)
        ->assertDontSee('data-site-migration', false);
});

test('the steps follow what has happened to the site', function (): void {
    [$user, $site, $production] = movingSite();
    expect(migrationStates($site))->toBe(['code' => 'done', 'data' => 'current', 'check' => 'waiting', 'domain' => 'waiting']);

    $upload = Action::create(['site_id' => $site->id, 'environment_id' => $production->id, 'user_id' => $user->id, 'type' => 'data_push', 'status' => 'failed', 'message' => 'Drupal did not start.']);
    expect(migrationStates($site)['data'])->toBe('failed');

    $upload->update(['status' => 'success']);
    $production->update(['drupal_installed_at' => now()]);
    expect(migrationStates($site))->toBe(['code' => 'done', 'data' => 'done', 'check' => 'current', 'domain' => 'waiting']);

    SiteDomain::factory()->for($site)->create(['verified' => true]);
    expect(migrationStates($site))->each->toBe('done')
        ->and(app(SiteMigration::class)->isMovingIn($site))->toBeFalse();
});

test('the guide names the environment in every step and command', function (): void {
    [$user, $site, $production] = movingSite();
    Environment::factory()->for($site)->create(['type' => 'development', 'slug' => 'develop', 'name' => 'develop', 'status' => 'active']);

    $this->actingAs($user)->get(route('exports.create', [$site->slug, 'tab' => 'import', 'env' => 'main']))->assertOk()
        ->assertSee('data-import-target="main"', false)
        ->assertSee('ddev push lifna --environment=LIFNA_CONFIRM_PUSH=acme/main')
        ->assertSee('data-import-step="allow"', false)
        ->assertSee(route('environments.data-uploads.store', [$site->slug, $production->id]), false);

    // Only Production is locked and has to be named.
    $this->get(route('exports.create', [$site->slug, 'tab' => 'import', 'env' => 'develop']))->assertOk()
        ->assertSee('data-import-target="develop"', false)
        ->assertSee('ddev push lifna')
        ->assertDontSee('LIFNA_CONFIRM_PUSH')
        ->assertDontSee('data-import-step="allow"', false);
});

test('the guide makes a short-lived token for that environment and shows the command to connect', function (): void {
    [$user, $site, $production] = movingSite();
    $page = route('exports.create', [$site->slug, 'tab' => 'import', 'env' => 'main']);

    $this->actingAs($user)->from($page)->followingRedirects()->post(route('sites.local-access-tokens.store', $site->slug), [
        'environment_id' => $production->id, 'name' => 'Move data to Production', 'abilities' => ['pull', 'push'], 'expires_in_days' => 7,
    ])->assertOk()->assertSee('data-import-target="main"', false)->assertSee('data-new-token', false)->assertSee('ddev lifna connect --site=acme --environment=main');

    $token = LocalAccessToken::query()->sole();
    expect($token->environment_id)->toBe($production->id)
        ->and($token->abilities)->toBe(['pull', 'push'])
        ->and($token->expires_at?->isBefore(now()->addDays(8)))->toBeTrue();

    // A token on its own connects nothing. The step is done once the project has signed in with it.
    $this->get($page)->assertSee('data-import-step="token" data-state="todo"', false);
    app(LocalAccessTokenService::class)->recordVerified($token);
    $this->get($page)->assertSee('data-import-step="token" data-state="done"', false);
});

test('unlocking Production shows until when, and only the owner may do it', function (): void {
    [$user, $site, $production] = movingSite();
    $page = route('exports.create', [$site->slug, 'tab' => 'import', 'env' => 'main']);

    $this->actingAs($user)->from($page)->followingRedirects()->post(route('environments.data-uploads.store', [$site->slug, $production->id]))
        ->assertOk()->assertSee('data-import-step="allow" data-state="done"', false)->assertSee('Lock Production now');
    $this->actingAs(User::factory()->create())->post(route('environments.data-uploads.store', [$site->slug, $production->id]))->assertForbidden();
});

test('the sites list and the site itself agree on what needs attention', function (): void {
    config(['lifna.error_tracking.enabled' => true]);
    [$user, $site, $production] = movingSite(['type' => 'new'], ['drupal_installed_at' => now()->subWeek(), 'health_ok' => false, 'health_message' => 'Timed out', 'last_health_check_at' => now()]);
    SiteDomain::factory()->for($site)->create(['domain' => 'www.acme.example', 'verified' => false]);
    ErrorIssue::create([
        'environment_id' => $production->id, 'fingerprint' => hash('sha256', 'moving'), 'type' => 'TypeError', 'message' => 'Broken',
        'status' => ErrorIssue::STATUS_OPEN, 'occurrences' => 1, 'first_seen_at' => now(), 'last_seen_at' => now(), 'latest_event' => [],
    ]);

    $alone = array_column(app(SiteCardSummary::class)->for($site->fresh())['needs'], 'key');
    $listed = app(SiteCardSummary::class);
    $sites = Site::with('environments')->get();
    $listed->preload($sites);

    expect($alone)->toBe(['not-responding', 'errors', 'domain'])
        ->and(array_column($listed->for($sites->sole())['needs'], 'key'))->toBe($alone);
    $page = $this->actingAs($user)->get(route('sites.show', $site->slug))->assertOk();
    foreach ($alone as $key) {
        expect(substr_count((string) $page->getContent(), 'data-site-need="' . $key . '"'))->toBe(1);
    }
});
