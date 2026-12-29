<?php

use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;

test('example sites are added to an empty install and can be opened', function (): void {
    config(['lifna.performance.enabled' => true, 'lifna.error_tracking.enabled' => true]);
    $user = User::factory()->create();

    $this->artisan('lifna:seed-examples', ['email' => $user->email])->assertSuccessful();

    expect(Site::query()->where('user_id', $user->id)->count())->toBe(3)
        ->and(Site::query()->where('hosting', 'dedicated')->count())->toBe(1)
        ->and(Server::query()->where('user_id', $user->id)->count())->toBe(1);

    $this->actingAs($user)->get(route('sites.index'))->assertOk()->assertSee('Kestrel Ceramics')->assertSee('Fernhill Dental');
    foreach (['sites.show', 'deployments.index', 'sites.backups', 'sites.domains', 'sites.environments', 'sites.radar'] as $route) {
        $this->actingAs($user)->get(route($route, 'example-kestrel-ceramics'))->assertOk();
    }
    $this->actingAs($user)->get(route('sites.radar', 'example-kestrel-ceramics'))->assertSee('Call to a member function label() on null');
    $this->actingAs($user)->get(route('security-updates.index', 'example-kestrel-ceramics'))->assertOk()
        ->assertSee('drupal/webform')
        ->assertSee('Review pull request')
        ->assertSee('Outstanding vulnerabilities');
    $this->actingAs($user)->get(route('sites.show', 'example-fernhill-dental'))->assertOk()->assertSee('fernhill-01');
    $this->actingAs($user)->get(route('servers.show', Server::query()->where('user_id', $user->id)->firstOrFail()))->assertOk();
});

test('running it twice adds nothing more', function (): void {
    $user = User::factory()->create();

    $this->artisan('lifna:seed-examples', ['email' => $user->email])->assertSuccessful();
    $this->artisan('lifna:seed-examples', ['email' => $user->email])->assertSuccessful();

    expect(Site::query()->count())->toBe(3);
});

test('example sites are refused on an install that has real sites', function (): void {
    $user = User::factory()->create();
    Site::factory()->for($user)->create();

    $this->artisan('lifna:seed-examples', ['email' => $user->email])->assertFailed();

    expect(Site::query()->count())->toBe(1);
});

test('example sites need an existing account', function (): void {
    $this->artisan('lifna:seed-examples', ['email' => 'nobody@example.com'])->assertFailed();

    expect(Site::query()->count())->toBe(0);
});

test('example sites can come with a new customer account that signs in', function (): void {
    Artisan::call('lifna:seed-examples', ['email' => 'Customer@Example.com', '--create' => true]);
    $output = Artisan::output();

    $user = User::query()->where('email', 'customer@example.com')->firstOrFail();
    $found = preg_match('/^Password: (\S{24})$/m', $output, $match);

    expect($found)->toBe(1)
        ->and($user->isAdmin())->toBeFalse()
        ->and(Hash::check($match[1] ?? '', (string) $user->password))->toBeTrue()
        ->and(Site::query()->where('user_id', $user->id)->count())->toBe(3);
});
