<?php

use App\Models\Server;
use App\Models\Site;
use App\Models\User;
use App\Services\BillingExemptionService;
use App\Services\BillingService;
use App\Services\WorkspaceSpendService;

function serverBilledSite(): Site
{
    $user = User::factory()->create();
    $server = Server::factory()->create(['name' => 'Acme box', 'status' => 'active', 'user_id' => $user->id]);

    return Site::factory()->create([
        'user_id' => $user->id,
        'hosting' => 'dedicated',
        'server_id' => $server->id,
        'billing_status' => 'server',
        'trial_ends_at' => null,
    ]);
}

test('a site on the customer\'s own server has Live features without a per-site plan', function (): void {
    $site = serverBilledSite();

    expect($site->isServerBilled())->toBeTrue()
        ->and($site->isFree())->toBeFalse()
        ->and($site->hasActiveBillingEntitlement())->toBeTrue();
});

test('the settings page shows the server plan instead of the trial and Live card', function (): void {
    $site = serverBilledSite();

    $this->actingAs($site->user)->get(route('sites.settings', $site->slug))->assertOk()
        ->assertSee('data-server-plan-card', false)
        ->assertSee('Included with your server')
        ->assertSee('Acme box')
        ->assertDontSee('data-plan-card', false)
        ->assertDontSee('Activate Live plan');
});

test('activating Live on a server-billed site changes nothing', function (): void {
    $site = serverBilledSite();

    app(BillingService::class)->activateBilling($site, $site->user);

    expect($site->fresh()->billing_status)->toBe('server')
        ->and($site->fresh()->billing_started_at)->toBeNull();
});

test('workspace spend lists a server-billed site at no plan price', function (): void {
    $row = app(WorkspaceSpendService::class)->siteRow(serverBilledSite());

    expect($row['plan'])->toBe('server')
        ->and($row['plan_label'])->toBe('On your server')
        ->and($row['plan_pence'])->toBe(0);
});

test('lifting a billing exemption puts a dedicated site back on the server plan', function (): void {
    $site = serverBilledSite();
    $exemptions = app(BillingExemptionService::class);

    $exemptions->set($site, true);
    expect($site->fresh()->billing_status)->toBe('exempt');

    $exemptions->set($site->fresh(), false);
    expect($site->fresh()->billing_status)->toBe('server');
});
