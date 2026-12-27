<?php

use App\Models\Action;
use App\Models\Backup;
use App\Models\EnvironmentWorker;
use App\Models\ErrorIssue;
use App\Models\PilotTask;
use App\Models\Site;
use App\Models\User;
use App\Services\Demo\DemoIsolation;
use App\Services\Demo\DemoMode;
use Illuminate\Support\Facades\Route;

beforeEach(function (): void {
    config(['lifna.features.client_access' => true]);
    config(['lifna.demo.enabled' => true, 'lifna.demo.password' => 'a-shared-demo-password-for-tests']);
    $this->artisan('lifna:demo:seed')->assertSuccessful();
});

function demoUser(string $local): User
{
    return User::where('email', DemoMode::email($local))->firstOrFail();
}

/**
 * Server-side access for every demo role, checked by request rather than by what the page hides.
 * Kestrel Ceramics belongs to the owner's team; Upland Rambles is the agency's client site.
 */
dataset('roles', [
    //            role         site  settings deploy upland admin
    'owner' => ['owner', 200, 200, 302, 403, 403],
    'team admin' => ['admin', 200, 200, 302, 403, 403],
    'developer' => ['developer', 200, 200, 302, 403, 403],
    'viewer' => ['viewer', 200, 403, 403, 403, 403],
    'new customer' => ['new', 403, 403, 403, 403, 403],
    'agency owner' => ['agency', 403, 403, 403, 200, 403],
    'agency client' => ['client', 403, 403, 403, 200, 403],
    'platform admin' => ['support', 403, 403, 403, 403, 200],
]);

test('each role gets exactly its access on the server', function (string $role, int $site, int $settings, int $deploy, int $upland, int $admin): void {
    $user = demoUser($role);
    $status = function (string $method, string $url) use ($user): int {
        $code = $this->actingAs($user)->{$method}($url)->getStatusCode();
        auth()->logout();

        return $code;
    };

    expect([
        'site' => $status('get', route('sites.show', 'kestrel-ceramics')),
        'settings' => $status('get', route('sites.settings', 'kestrel-ceramics')),
        'variables' => $status('get', route('sites.settings', ['kestrel-ceramics', 'tab' => 'variables'])),
        'deploy' => $status('post', route('deployments.deploy', ['kestrel-ceramics', 'main'])),
        'upland' => $status('get', route('sites.show', 'upland-rambles')),
        'admin' => $status('get', route('admin.dashboard')),
    ])->toBe([
        'site' => $site,
        'settings' => $settings,
        'variables' => $settings,
        'deploy' => $deploy,
        'upland' => $upland,
        'admin' => $admin,
    ]);
})->with('roles');

/**
 * Every route that changes a site, with ids from the demo data. New write routes join this list on their own.
 *
 * @return array<string, array{string, string}>
 */
function siteWriteRoutes(Site $site): array
{
    $env = $site->environments()->where('type', 'production')->firstOrFail();
    $ids = [
        'slug' => $site->slug,
        'envSlug' => $env->slug,
        'environment' => $env->id,
        'action' => Action::where('site_id', $site->id)->where('status', 'failed')->where('type', 'deploy')->value('id'),
        'addon' => 'storage',
        'backup' => Backup::where('site_id', $site->id)->value('id'),
        'domain' => $site->domains()->value('id'),
        'key' => 'APP_KEY',
        'issue' => ErrorIssue::where('environment_id', $env->id)->value('id'),
        'worker' => EnvironmentWorker::where('environment_id', $env->id)->value('id'),
        'provider' => 'logzio',
        'token' => 1,
        'task' => PilotTask::where('site_id', $site->id)->value('id'),
    ];
    $routes = [];
    foreach (Route::getRoutes() as $route) {
        $method = collect($route->methods())->first(fn (string $m): bool => in_array($m, ['POST', 'PUT', 'PATCH', 'DELETE'], true));
        if ($method === null) {
            continue;
        }
        if (! str_starts_with((string) $route->uri(), 'sites/{slug}')) {
            continue;
        }
        // Measuring storage again changes nothing, so anyone who can see the site may ask for it.
        if ($route->getName() === 'sites.storage.refresh') {
            continue;
        }
        $parameters = array_intersect_key($ids, array_flip($route->parameterNames()));
        $routes[(string) $route->getName()] = [$method, route((string) $route->getName(), $parameters)];
    }

    return $routes;
}

test('no write route of a site lets a viewer or an outsider through', function (string $role): void {
    $site = Site::where('slug', 'kestrel-ceramics')->firstOrFail();
    $user = demoUser($role);
    $routes = siteWriteRoutes($site);

    $let = [];
    foreach ($routes as $name => [$method, $url]) {
        $code = $this->actingAs($user)->call($method, $url)->getStatusCode();
        if (! in_array($code, [403, 404], true)) {
            $let[$name] = $code;
        }
    }

    expect(count($routes))->toBeGreaterThan(60)
        ->and($let)->toBe([]);
})->with(['viewer', 'new', 'agency', 'client', 'support']);

test('a viewer can see test environments, backups and activity but not delete, download, retry or cancel', function (): void {
    $site = Site::where('slug', 'kestrel-ceramics')->firstOrFail();
    $viewer = demoUser('viewer');
    $preview = $site->environments()->where('type', 'preview')->firstOrFail();
    $backup = Backup::where('site_id', $site->id)->where('status', 'complete')->firstOrFail();
    $failed = Action::where('site_id', $site->id)->firstOrFail();

    $this->actingAs($viewer)->delete(route('environments.destroy', [$site->slug, $preview->slug]))->assertForbidden();
    $this->actingAs($viewer)->get(route('backups.download', [$site->slug, $backup->id, 'db']))->assertForbidden();
    foreach (['cron', 'cache_clear', 'sync', 'provision', 'deploy'] as $type) {
        $failed->update(['type' => $type, 'status' => 'failed']);
        $this->actingAs($viewer)->post(route('actions.retry', [$site->slug, $failed->id]))->assertForbidden();
    }
    $failed->update(['status' => 'running']);
    $this->actingAs($viewer)->post(route('actions.cancel', [$site->slug, $failed->id]))->assertForbidden();

    expect($preview->fresh()->trashed())->toBeFalse()->and($failed->fresh()->status)->toBe('running');

    $page = $this->actingAs($viewer)->get(route('environments.show', [$site->slug, 'main']))->assertOk();
    $page->assertDontSee('data-deploy-form data-primary-deploy-form>', false)->assertDontSee('id="run-cron-main"', false)->assertDontSee('Admin login');
    $this->actingAs($viewer)->get(route('sites.backups', $site->slug))->assertOk()->assertDontSee('Back up now')->assertDontSee('Download database');
});

test('visiting an example site explains itself instead of opening an address that does not exist', function (): void {
    $this->actingAs(demoUser('viewer'))->get(route('environments.open', ['kestrel-ceramics', 'main']))
        ->assertRedirect(route('environments.show', ['kestrel-ceramics', 'main']))
        ->assertSessionHas('info');
});

test('a demo deploy succeeds, can be made to fail and recovers, all without a real server', function (): void {
    $site = Site::where('slug', 'kestrel-ceramics')->firstOrFail();
    $env = $site->environments()->where('slug', 'develop')->firstOrFail();
    $owner = demoUser('owner');
    $deploy = function () use ($site, $env, $owner): string {
        $this->actingAs($owner)->post(route('deployments.deploy', [$site->slug, $env->slug]))->assertRedirect();

        return (string) $env->deployments()->latest('id')->firstOrFail()->status;
    };

    expect($deploy())->toBe('success');
    $env->update(['build_commands' => "npm ci\nexit 1", 'inherit_build_commands' => false]);
    expect($deploy())->toBe('failed')
        ->and($env->deployments()->latest('id')->firstOrFail()->log)->toContain('exit code 1');
    $env->update(['build_commands' => 'npm ci']);
    expect($deploy())->toBe('success')->and($env->fresh()->status)->toBe('active');
});

test('a demo never talks to Stripe, whatever keys are set', function (): void {
    config(['cashier.secret' => 'sk_test_example', 'cashier.key' => 'pk_test_example', 'lifna.live_plan_stripe_price_id' => 'price_example']);

    DemoIsolation::apply();

    expect(config('cashier.secret'))->toBeNull()
        ->and(config('cashier.key'))->toBeNull()
        ->and(config('lifna.live_plan_stripe_price_id'))->toBeNull();
});

test('an agency is never shown the settings only the person running Lifna can change', function (): void {
    $this->actingAs(demoUser('agency'))
        ->get(route('agency.dashboard'))
        ->assertOk()
        ->assertSee('Copy prompt')
        ->assertDontSee('LIFNA_OPENAI_API_KEY')
        ->assertDontSee('AI not configured');
});
