<?php

use App\Jobs\ProvisionSiteJob;
use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Role::firstOrCreate(['name' => 'customer', 'guard_name' => 'web']);
});

test('customer can create new Drupal CMS site', function () {
    Queue::fake();

    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');

    $response = $this->actingAs($user)->post(route('sites.store'), [
        'name' => 'My Drupal Site',
        'slug' => 'my-drupal-site',
        'type' => 'new',
    ]);

    $response->assertRedirect();

    $site = Site::where('slug', 'my-drupal-site')->first();
    expect($site)->not->toBeNull();
    expect($site->type)->toBe('new');
    expect($site->status)->toBe('provisioning');
    expect($site->billing_status)->toBe('free');

    Queue::assertPushed(ProvisionSiteJob::class);
});

test('customer can import GitHub project', function () {
    Queue::fake();

    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');

    $response = $this->actingAs($user)->post(route('sites.store'), [
        'name' => 'Imported Site',
        'slug' => 'imported-site',
        'type' => 'github',
        'git_remote_url' => 'https://github.com/example/drupal-site.git',
        'git_default_branch' => 'main',
        'git_develop_branch' => 'develop',
    ]);

    $response->assertRedirect();

    $site = Site::where('slug', 'imported-site')->first();
    expect($site->type)->toBe('github');
    expect($site->git_remote_url)->toBe('https://github.com/example/drupal-site.git');
    expect($site->git_provider)->toBe('github');
});

test('free site has no billing at creation', function () {
    Queue::fake();

    $user = User::factory()->create(['account_type' => 'customer']);
    $user->assignRole('customer');

    $this->actingAs($user)->post(route('sites.store'), [
        'name' => 'Free Site',
        'slug' => 'free-site',
        'type' => 'new',
    ]);

    $site = Site::where('slug', 'free-site')->first();
    expect($site->billing_status)->toBe('free');
    expect($site->stripe_subscription_id)->toBeNull();
});
