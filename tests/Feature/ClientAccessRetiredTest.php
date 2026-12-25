<?php

declare(strict_types=1);

use App\Models\Agency;
use App\Models\Site;
use App\Models\User;

beforeEach(function (): void {
    $this->owner = User::factory()->create(['account_type' => 'agency']);
    $this->agency = Agency::create(['owner_id' => $this->owner->id, 'name' => 'Studio', 'slug' => 'studio', 'email' => 'studio@example.test']);
    $this->client = User::factory()->create();
    $this->site = Site::factory()->create(['user_id' => $this->client->id, 'agency_id' => $this->agency->id]);
});

test('client access is off unless an install turns it on', function (): void {
    expect(config('lifna.features.client_access'))->toBeFalse();
});

test('an agency keeps its records but cannot add clients, seats, prices or tasks', function (): void {
    $this->actingAs($this->owner)->get(route('agency.dashboard'))->assertOk()
        ->assertSee('Client accounts are no longer offered')->assertDontSee('New client site')->assertDontSee('Generate tasks');
    $this->get(route('agency.tasks.index'))->assertOk()->assertDontSee('New task');

    foreach ([route('agency.team.store'), route('agency.tasks.store'), route('agency.markup', $this->site->slug), route('agency.discount.apply')] as $url) {
        $this->post($url)->assertNotFound();
    }
});

test('neither Clients nor Tasks is in the sidebar', function (): void {
    $keys = array_column(app(App\Services\AppNavigation::class)->workspace($this->owner), 'key');

    expect($keys)->not->toContain('clients')->not->toContain('agency-tasks');
});

test('nobody’s access changes', function (): void {
    expect($this->client->can('update', $this->site))->toBeTrue();
    $this->agency->members()->attach($this->owner, ['role' => 'owner']);
    expect($this->owner->fresh()->can('view', $this->site))->toBeTrue()
        ->and(User::factory()->create()->can('view', $this->site))->toBeFalse();
});

test('the review lists client accounts without names or changes', function (): void {
    $before = $this->site->fresh()->getAttributes();
    $this->artisan('lifna:client-accounts')->expectsOutputToContain('Agency ' . $this->agency->id)->doesntExpectOutputToContain($this->client->email)->assertSuccessful();

    expect($this->site->fresh()->getAttributes())->toBe($before);
});
