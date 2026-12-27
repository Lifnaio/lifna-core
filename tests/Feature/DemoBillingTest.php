<?php

declare(strict_types=1);

use App\Enums\WorkspaceBillingState as State;
use App\Models\Team;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Billing\Workspaces\SubscriptionGateway;
use App\Services\Billing\Workspaces\WorkspaceBilling;
use App\Services\Demo\DemoIsolation;
use App\Services\Demo\SimulatedSubscriptionGateway;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    config(['lifna.demo.enabled' => true, 'lifna.demo.password' => 'a-shared-demo-password-for-tests']);
    app(DemoIsolation::class)->apply();
    Http::preventStrayRequests();
    $this->artisan('lifna:demo:seed')->assertSuccessful();
    $this->person = User::where('email', 'billing@demo.lifna.test')->firstOrFail();
});

function demoWorkspace(string $team): Workspace
{
    return Workspace::forTeam(Team::where('name', $team)->firstOrFail());
}

test('a demo has a workspace in every billing state', function (): void {
    expect(app(SubscriptionGateway::class))->toBeInstanceOf(SimulatedSubscriptionGateway::class);
    $states = $this->person->teams->map(fn (Team $team): State => app(WorkspaceBilling::class)->state(Workspace::forTeam($team)))->unique();

    expect($states->all())->toContain(State::Trial, State::Active, State::Grace, State::Paused);
});

test('the simulated journey pays, moves up, cancels and keeps a plan without Stripe', function (): void {
    $workspace = demoWorkspace('Tidewell Pottery');
    $this->actingAs($this->person)->withSession(['current_team_id' => $workspace->team_id]);
    $billing = fn () => $workspace->fresh()->subscription();

    $this->get(route('workspace.subscription.change', 'professional'))->assertOk();
    $this->post(route('workspace.subscription.change.store', 'professional'), ['proration_date' => now()->timestamp])->assertRedirect(route('workspace.overview'));
    expect($billing()->plan_key)->toBe('professional');
    $this->post(route('workspace.subscription.cancel.store'));
    expect($billing()->cancels_at)->not->toBeNull();
    $this->post(route('workspace.subscription.keep'));
    expect($billing()->cancels_at)->toBeNull();
});

test('a trial buys a plan through the simulated checkout, and a declined card changes nothing', function (): void {
    $workspace = demoWorkspace('Quayside Collective');
    $this->actingAs($this->person)->withSession(['current_team_id' => $workspace->team_id]);
    $url = $this->post(route('workspace.subscription.checkout', 'starter'), ['terms_accepted' => '1'])->headers->get('Location');

    $this->get($url)->assertOk();
    $this->post($url, ['card' => 'declined'])->assertRedirect(route('workspace.subscription'));
    expect(app(WorkspaceBilling::class)->state($workspace->fresh()))->toBe(State::Trial);
    $this->post($url, ['card' => 'accepted']);
    expect(app(WorkspaceBilling::class)->state($workspace->fresh()))->toBe(State::Active);
});

test('paying an overdue invoice brings a workspace back', function (): void {
    $workspace = demoWorkspace('Copperline Cycles');
    $this->actingAs($this->person)->withSession(['current_team_id' => $workspace->team_id]);
    $url = $this->post(route('workspace.subscription.portal'))->headers->get('Location');
    $this->get($url)->assertOk();
    $this->post($url);

    expect(app(WorkspaceBilling::class)->state($workspace->fresh()))->toBe(State::Active);
});

test('billing details can be edited on a demo, and no real card is asked for', function (): void {
    $workspace = demoWorkspace('Copperline Cycles');
    $this->actingAs($this->person)->withSession(['current_team_id' => $workspace->team_id]);

    $this->put(route('workspace.billing.details'), ['billing_name' => 'Copperline Ltd', 'billing_email' => 'pay@example.com', 'line1' => '2 Example Street', 'city' => 'Leeds', 'postal_code' => 'LS1 1AA', 'country' => 'GB'])
        ->assertSessionHasNoErrors();
    $this->get(route('workspace.billing'))->assertOk()->assertSee('Copperline Ltd')->assertSee('2 Example Street')->assertDontSee('data-card-form', false)->assertSee('/demo/portal/', false);
});

test('the demo starts a plan yearly, renews it a year later and can go back to monthly', function (): void {
    $workspace = demoWorkspace('Quayside Collective');
    $this->actingAs($this->person)->withSession(['current_team_id' => $workspace->team_id]);
    $url = $this->post(route('workspace.subscription.checkout', 'starter'), ['billing' => 'year', 'terms_accepted' => '1'])->headers->get('Location');
    $this->get($url)->assertOk()->assertSee('£150 a year');
    $this->post($url, ['card' => 'accepted']);
    $paid = $workspace->fresh()->subscription();
    expect($paid->billing_interval->value)->toBe('year')
        ->and($paid->price_pence)->toBe(15000)
        ->and($paid->current_period_ends_at->isSameDay(now()->addYear()))->toBeTrue();

    $this->post(route('workspace.subscription.change.store', 'starter'), ['billing' => 'month'])->assertSessionHasNoErrors();
    $this->travelTo($paid->current_period_ends_at->copy()->addHour());
    $this->artisan('lifna:workspace-billing')->assertSuccessful();
    $renewed = $workspace->fresh()->subscription();
    expect($renewed->billing_interval->value)->toBe('month')
        ->and($renewed->price_pence)->toBe(1500)
        ->and($renewed->current_period_ends_at->lte(now()->addMonth()))->toBeTrue();
});
