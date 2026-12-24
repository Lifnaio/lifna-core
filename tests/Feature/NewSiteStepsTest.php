<?php

declare(strict_types=1);

use App\Jobs\ProvisionSiteJob;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Billing\PlanCatalogue;
use App\Services\Billing\Workspaces\WorkspaceSubscriptions;
use App\Services\Demo\DemoIsolation;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function stepsServer(User $owner, array $attributes = []): Server
{
    return Server::factory()->create($attributes + ['user_id' => $owner->id, 'pool' => 'dedicated', 'provider' => 'manual', 'status' => 'active']);
}

/** Demos run workspace billing, so a person needs a plan before a server. */
function startDemoTrial(User $user): void
{
    config()->set('lifna.plans.trial.card_required', false);
    app(WorkspaceSubscriptions::class)->startTrial(Workspace::forUser($user), app(PlanCatalogue::class)->onSale()[0], $user);
}

function currentStep(string $html): ?string
{
    return preg_match('/New site\. Step (\d) of 5(?: failed)?: ([^"]+)"/', $html, $found) === 1 ? $found[1] . ' ' . $found[2] : null;
}

test('a site being made shows the building step, and a failed one stays on it', function (string $status): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create(['status' => $status]);

    expect(currentStep((string) $this->actingAs($user)->get(route('sites.show', $site->slug))->assertOk()->getContent()))->toBe('4 Building');
})->with(['provisioning', 'failed']);

test('a built site waiting for the Drupal installer is on the last step, and the steps go once Drupal is set up', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create(['status' => 'active']);
    $production = Environment::factory()->for($site)->create(['type' => 'production', 'slug' => 'main', 'status' => 'active', 'drupal_installed_at' => null]);

    expect(currentStep((string) $this->actingAs($user)->get(route('sites.show', $site->slug))->getContent()))->toBe('5 Drupal setup');

    $production->update(['drupal_installed_at' => now()]);

    expect(currentStep((string) $this->actingAs($user)->get(route('sites.show', $site->slug))->getContent()))->toBeNull();
});

test('a demo site is placed on the server that was picked and waits for its installer, as a real one does', function (): void {
    config(['lifna.demo.enabled' => true, 'lifna.pod.enabled' => true]);
    DemoIsolation::apply();
    $user = User::factory()->create();
    startDemoTrial($user);
    $server = stepsServer($user);
    $site = Site::factory()->for($user)->create(['status' => 'provisioning', 'hosting' => 'dedicated', 'server_id' => $server->id]);

    ProvisionSiteJob::dispatchSync($site);

    $production = $site->fresh()->productionEnvironment;
    expect($site->fresh()->status)->toBe('active')
        ->and($production->server_id)->toBe($server->id)
        ->and($production->drupal_installed_at)->toBeNull()
        ->and(Deployment::query()->where('site_id', $site->id)->count())->toBe(0);
});

test('a demo cannot pick a provider and says which ones Lifna supports and which are only planned', function (): void {
    config(['lifna.demo.enabled' => true, 'lifna.pod.enabled' => true, 'lifna.hetzner.api_token' => 'real-token', 'lifna.digitalocean.api_token' => 'real-token']);
    DemoIsolation::apply();
    $user = User::factory()->create();
    startDemoTrial($user);

    $this->actingAs($user)->get(route('servers.create'))->assertOk()
        ->assertSeeInOrder(['Your own server', 'Simulated in this demo', 'Not available to pick', 'Hetzner Cloud', 'Off in this demo', 'Amazon Web Services', 'Planned'])
        ->assertDontSee('name="provider" value="hetzner"', false);
});

test('storage that was never measured is not shown as zero, and only servers Lifna can resize offer it', function (): void {
    config(['lifna.pod.enabled' => true]);
    $user = User::factory()->create();
    $site = Site::factory()->for($user)->create(['status' => 'active', 'hosting' => 'dedicated', 'server_id' => stepsServer($user)->id]);

    $this->actingAs($user)->get(route('sites.show', $site->slug))->assertOk()
        ->assertSee('data-storage-unmeasured', false)->assertDontSee('0 MB')->assertDontSee('/size"', false);
});
