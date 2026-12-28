<?php

use App\Jobs\ProcessDeletionJob;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use App\Services\MockSiteProvisioningService;
use App\Services\SiteProvisioningService;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    app()->bind(SiteProvisioningService::class, MockSiteProvisioningService::class);
    $this->user = User::factory()->create(['account_type' => 'customer']);
    $this->site = Site::factory()->for($this->user)->create(['name' => 'Acme  & Sons', 'slug' => 'acme']);
    $this->preview = Environment::factory()->for($this->site)->create(['type' => 'development', 'name' => 'feature/new-menu', 'slug' => 'feature-new-menu', 'status' => 'active']);
});

test('a site is only deleted once its name is typed', function (array $input): void {
    Queue::fake();

    $this->actingAs($this->user)->from(route('sites.settings', 'acme'))->delete(route('sites.destroy', 'acme'), $input)
        ->assertRedirect(route('sites.settings', 'acme'))
        ->assertSessionHasErrors('confirm_name');

    expect($this->site->fresh()->status)->not->toBe('deleting');
    Queue::assertNothingPushed();
})->with([
    'nothing sent' => [[]],
    'empty' => [['confirm_name' => '']],
    'a list' => [['confirm_name' => ['Acme & Sons']]],
    'the slug' => [['confirm_name' => 'acme']],
    'other capitals' => [['confirm_name' => 'acme & sons']],
]);

test('typing the site name as the page shows it deletes the site', function (): void {
    Queue::fake();

    $this->actingAs($this->user)->delete(route('sites.destroy', 'acme'), ['confirm_name' => ' Acme & Sons '])
        ->assertRedirect(route('sites.index'))
        ->assertSessionHasNoErrors();

    expect($this->site->fresh()->status)->toBe('deleting');
    Queue::assertPushed(ProcessDeletionJob::class);
});

test('an environment is only deleted once its name is typed', function (): void {
    $url = route('environments.destroy', ['acme', 'feature-new-menu']);

    $this->actingAs($this->user)->delete($url)->assertSessionHasErrors('confirm_name');
    $this->actingAs($this->user)->delete($url, ['confirm_name' => 'Acme & Sons'])->assertSessionHasErrors('confirm_name');
    expect(Environment::whereKey($this->preview->id)->exists())->toBeTrue();

    $this->actingAs($this->user)->delete($url, ['confirm_name' => 'feature/new-menu'])
        ->assertRedirect(route('sites.show', 'acme'))
        ->assertSessionHasNoErrors();
    expect(Environment::whereKey($this->preview->id)->exists())->toBeFalse();
});

test('an administrator types the site name too', function (): void {
    Queue::fake();
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $admin = User::factory()->create(['account_type' => 'admin']);
    $admin->assignRole('admin');

    $this->actingAs($admin)->delete(route('admin.sites.destroy', $this->site), ['confirm_name' => 'DELETE SITE', 'delete_environments' => '1'])
        ->assertSessionHasErrors('confirm_name');

    expect($this->site->fresh()->status)->not->toBe('deleting');
});

test('the delete dialogs ask for the name', function (): void {
    $this->actingAs($this->user)->get(route('sites.settings', 'acme'))
        ->assertOk()
        ->assertSee('data-confirm-name="Acme  &amp; Sons"', false);
    $this->actingAs($this->user)->get(route('environments.show', ['acme', 'feature-new-menu']))
        ->assertOk()
        ->assertSee('data-confirm-name="feature/new-menu"', false);
});
