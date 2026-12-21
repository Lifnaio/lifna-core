<?php

use App\Models\User;
use App\Services\Demo\DemoMode;

beforeEach(function (): void {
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
    'platform admin' => ['support', 200, 200, 302, 200, 200],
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
