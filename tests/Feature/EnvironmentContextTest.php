<?php

declare(strict_types=1);

use App\Models\DataExportRequest;
use App\Models\Environment;
use App\Models\ErrorIssue;
use App\Models\Site;
use App\Models\User;
use App\Services\EnvironmentService;
use App\Services\SelectedEnvironment;

/**
 * @return array{User, Site, array<string, Environment>}
 */
function environmentContextSite(): array
{
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create(['slug' => 'acme']);
    $make = fn (string $slug, string $type): Environment => Environment::factory()->for($site)->create(['slug' => $slug, 'name' => $slug, 'type' => $type, 'branch' => $slug, 'status' => 'active']);

    return [$user, $site, [
        'main' => $make('main', 'production'),
        'develop' => $make('develop', 'development'),
        'pr-42' => $make('pr-42', 'preview'),
        'update-webform' => $make('update-webform', 'update'),
    ]];
}

/** The pages a person moves between while working on one environment. */
function environmentContextPages(Site $site): array
{
    return [
        'monitoring' => route('sites.radar', $site->slug),
        'backups' => route('sites.backups', $site->slug),
        'export' => route('exports.create', $site->slug),
        'import' => route('exports.create', [$site->slug, 'tab' => 'import']),
        'ddev' => route('exports.create', [$site->slug, 'tab' => 'ddev']),
        'deployments' => route('deployments.index', $site->slug),
        'variables' => route('sites.settings', [$site->slug, 'tab' => 'variables']),
        'workers' => route('sites.settings', [$site->slug, 'tab' => 'workers']),
        'build' => route('sites.settings', [$site->slug, 'tab' => 'build']),
    ];
}

function environmentContextPicked(string $html): ?string
{
    return preg_match('/data-shown="([^"]+)"/', $html, $match) === 1 ? $match[1] : null;
}

dataset('environment kinds', ['main', 'develop', 'pr-42', 'update-webform']);

test('every section keeps the environment opened first', function (string $slug): void {
    [$user, $site, $environments] = environmentContextSite();
    $this->actingAs($user)->get(route('environments.show', [$site->slug, $slug]))->assertOk();

    foreach (environmentContextPages($site) as $name => $url) {
        $response = $this->followingRedirects()->get($url)->assertOk();
        expect(environmentContextPicked((string) $response->getContent()))->toBe($slug, $name);
    }
    expect($environments[$slug]->slug)->toBe($slug);
})->with('environment kinds');

test('Monitoring, Backups and Export link to each other with the same environment', function (string $slug): void {
    [$user, $site] = environmentContextSite();

    foreach (['sites.radar', 'sites.backups', 'exports.create', 'sites.show', 'sites.domains', 'sites.usage', 'sites.environments'] as $route) {
        $response = $this->actingAs($user)->get(route($route, [$site->slug, 'env' => $slug]))->assertOk();
        foreach (['sites.radar', 'sites.backups', 'exports.create', 'deployments.index', 'sites.settings', 'sites.show'] as $target) {
            $response->assertSee('href="' . route($target, [$site->slug, 'env' => $slug]) . '"', false);
        }
        $response->assertSee('data-current-environment', false)->assertSee('href="' . route('environments.show', [$site->slug, $slug]) . '"', false);
    }
})->with('environment kinds');

test('site-wide settings do not let go of the environment', function (): void {
    [$user, $site] = environmentContextSite();

    foreach (['plan', 'services', 'email', 'access', 'export'] as $siteWide) {
        $response = $this->actingAs($user)->get(route('sites.settings', [$site->slug, 'tab' => $siteWide, 'env' => 'pr-42']))->assertOk();
        foreach (['build', 'variables', 'workers'] as $tab) {
            $response->assertSee(e(route('sites.settings', [$site->slug, 'tab' => $tab, 'env' => 'pr-42'])), false);
        }
    }

    // Variables for every environment is a choice of its own, and coming back from it returns to the preview.
    $this->get(route('sites.settings', [$site->slug, 'tab' => 'variables', 'env' => 'site']))->assertOk()->assertSee('data-shown="site"', false)
        ->assertSee(e(route('sites.settings', [$site->slug, 'tab' => 'workers', 'env' => 'pr-42'])), false);
});

test('an address without an environment is given the one being worked on', function (): void {
    [$user, $site] = environmentContextSite();
    $this->actingAs($user)->get(route('sites.radar', [$site->slug, 'env' => 'pr-42']))->assertOk();

    $this->get(route('exports.create', [$site->slug, 'tab' => 'ddev']))->assertRedirect(route('exports.create', [$site->slug, 'tab' => 'ddev', 'env' => 'pr-42']));
    // Naming another environment is an explicit choice, and from then on that one is kept.
    $this->get(route('sites.backups', [$site->slug, 'env' => 'main']))->assertOk();
    expect(environmentContextPicked((string) $this->get(route('exports.create', $site->slug))->assertOk()->getContent()))->toBe('main');
});

test('older addresses with ?environment= open the same environment', function (): void {
    [$user, $site, $environments] = environmentContextSite();

    foreach (['pr-42', (string) $environments['pr-42']->id] as $value) {
        $this->actingAs($user)->get(route('exports.create', [$site->slug, 'environment' => $value]))
            ->assertRedirect(route('exports.create', [$site->slug, 'env' => 'pr-42']));
    }
});

test('an environment that does not exist is an error on every page, never Production', function (): void {
    [$user, $site, $environments] = environmentContextSite();
    $elsewhere = Environment::factory()->for(Site::factory()->for($user)->create())->create(['slug' => 'other-site-only']);
    $environments['develop']->delete();

    foreach (['gone', 'develop', $elsewhere->slug] as $missing) {
        foreach (environmentContextPages($site) as $url) {
            $this->actingAs($user)->get($url . (str_contains((string) $url, '?') ? '&' : '?') . 'env=' . $missing)
                ->assertNotFound()
                ->assertSee('Environment not found')
                ->assertDontSee('data-environment-picker', false);
        }
        $this->get(route('environments.show', [$site->slug, $missing]))->assertNotFound()->assertSee('Environment not found');
    }
    $this->getJson(route('sites.radar', [$site->slug, 'env' => 'gone']))->assertNotFound()->assertJsonStructure(['message']);
});

test('an environment deleted while it was being worked on is an error once, then the site starts again', function (): void {
    [$user, $site, $environments] = environmentContextSite();
    $this->actingAs($user)->get(route('sites.backups', [$site->slug, 'env' => 'pr-42']))->assertOk();
    $environments['pr-42']->delete();

    $this->get(route('sites.backups', $site->slug))->assertNotFound()->assertSee('Environment not found');
    $this->get(route('sites.backups', $site->slug))->assertOk()->assertSee('data-shown="main"', false);
});

test('someone without access to the site learns nothing about its environments', function (): void {
    [, $site] = environmentContextSite();

    foreach (['pr-42', 'gone'] as $slug) {
        $this->actingAs(User::factory()->create())->get(route('sites.backups', [$site->slug, 'env' => $slug]))->assertForbidden()->assertDontSee('Environment not found');
    }
});

test('a page polling in another tab does not change the environment being worked on', function (): void {
    [$user, $site] = environmentContextSite();
    $this->actingAs($user)->get(route('sites.radar', [$site->slug, 'env' => 'pr-42']))->assertOk();

    $this->withHeaders(['Sec-Fetch-Dest' => 'empty'])->get(route('sites.radar', [$site->slug, 'env' => 'main']))->assertOk();

    $this->withHeaders(['Sec-Fetch-Dest' => 'document'])->get(route('sites.backups', $site->slug))->assertRedirect(route('sites.backups', [$site->slug, 'env' => 'pr-42']));
});

test('the forms on a page act on the environment the page names', function (string $slug): void {
    [$user, $site, $environments] = environmentContextSite();
    $id = $environments[$slug]->id;

    $this->actingAs($user)->get(route('sites.backups', [$site->slug, 'env' => $slug]))->assertOk()
        ->assertSee('action="' . route('backups.store', [$site->slug, $slug]) . '"', false);

    foreach (['ddev', 'import', 'export'] as $tab) {
        $page = (string) $this->get(route('exports.create', [$site->slug, 'tab' => $tab, 'env' => $slug]))->assertOk()->getContent();
        expect(substr_count($page, 'name="environment_id" value="' . $id . '"'))->toBe(1)
            ->and(preg_match_all('/name="environment_id"/', $page))->toBe(1);
    }
})->with('environment kinds');

test('an export and a DDEV token go to the preview they were asked for', function (): void {
    Illuminate\Support\Facades\Queue::fake();
    [$user, $site, $environments] = environmentContextSite();
    $preview = $environments['pr-42'];

    $this->actingAs($user)->post(route('exports.store', $site->slug), ['environment_id' => $preview->id, 'type' => 'site_db', 'gdpr_acknowledged' => '1'])->assertSessionHasNoErrors();
    $export = DataExportRequest::query()->sole();
    expect($export->environment_id)->toBe($preview->id);
    // The export's own page belongs to that preview too.
    $this->get(route('exports.show', $export))->assertOk()->assertSee('href="' . route('sites.backups', [$site->slug, 'env' => 'pr-42']) . '"', false);

    $this->post(route('sites.local-access-tokens.store', $site->slug), ['environment_id' => $preview->id, 'name' => 'Laptop', 'abilities' => ['pull']])
        ->assertSessionHas('local_access_token', fn (array $token): bool => $token['environment_slug'] === 'pr-42');
});

test('operations refuse an environment of another site', function (): void {
    Illuminate\Support\Facades\Queue::fake();
    [$user, $site] = environmentContextSite();
    $other = Environment::factory()->for(Site::factory()->create())->create(['status' => 'active', 'slug' => 'theirs']);

    $this->actingAs($user)->post(route('exports.store', $site->slug), ['environment_id' => $other->id, 'type' => 'site_db', 'gdpr_acknowledged' => '1'])->assertNotFound();
    $this->post(route('sites.local-access-tokens.store', $site->slug), ['environment_id' => $other->id, 'abilities' => ['pull']])->assertNotFound();
    $this->post(route('backups.store', [$site->slug, $other->slug]))->assertNotFound();
    $this->post(route('deployments.deploy', [$site->slug, $other->slug]))->assertNotFound();
    $this->post(route('environments.sync', [$site->slug, 'develop']), ['source' => $other->slug, 'confirmed' => '1'])->assertNotFound();
    Illuminate\Support\Facades\Queue::assertNothingPushed();
});

test('a stopped environment is not swapped for a running one on Export', function (): void {
    [$user, $site, $environments] = environmentContextSite();
    $environments['pr-42']->update(['status' => 'failed']);

    $this->actingAs($user)->get(route('exports.create', [$site->slug, 'tab' => 'export', 'env' => 'pr-42']))->assertOk()
        ->assertSee('data-shown="pr-42"', false)
        ->assertSee('can’t be exported right now');
});

test('a preview is never quietly copied from Production when its source is missing', function (): void {
    [, $site] = environmentContextSite();

    expect(fn () => app(EnvironmentService::class)->createPreviewEnvironment($site, 'feature/new', 'gone'))->toThrow(RuntimeException::class, 'Choose an existing environment');
});

test('sidebar counts belong to the environment the section opens on', function (): void {
    [$user, $site, $environments] = environmentContextSite();
    config(['lifna.error_tracking.enabled' => true]);
    foreach ([1, 2] as $n) {
        ErrorIssue::create([
            'environment_id' => $environments['main']->id, 'fingerprint' => hash('sha256', "context-{$n}"), 'type' => 'TypeError', 'message' => "Broken {$n}",
            'status' => ErrorIssue::STATUS_OPEN, 'occurrences' => 1, 'first_seen_at' => now(), 'last_seen_at' => now(), 'latest_event' => [],
        ]);
    }

    $this->actingAs($user)->get(route('sites.radar', [$site->slug, 'env' => 'main']))->assertSee('2 open errors on Production in the last day');
    $this->get(route('sites.radar', [$site->slug, 'env' => 'pr-42']))->assertDontSee('open errors on');
});

test('security update copies have no settings to edit, and do not show Production’s', function (): void {
    [$user, $site] = environmentContextSite();

    foreach (['build', 'variables', 'workers'] as $tab) {
        $this->actingAs($user)->get(route('sites.settings', [$site->slug, 'tab' => $tab, 'env' => 'update-webform']))->assertOk()
            ->assertSee('data-managed-copy', false)
            ->assertDontSee('data-env-form', false)
            ->assertDontSee('data-workers-list', false);
    }
    expect(SelectedEnvironment::SCOPES)->toBe(['all', 'site']);
});
