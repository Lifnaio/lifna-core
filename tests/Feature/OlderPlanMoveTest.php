<?php

declare(strict_types=1);

use App\Enums\TeamRole;
use App\Exceptions\WorkspaceBillingException;
use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Billing\PlanCatalogue;
use App\Services\Billing\Workspaces\OlderPlanMove;
use App\Services\Billing\Workspaces\SubscriptionGateway;
use App\Services\Billing\Workspaces\WorkspaceSubscriptions;
use App\Services\PodEnrolmentService;
use Spatie\Permission\Models\Role;
use Tests\Support\FakeSubscriptionGateway;

beforeEach(function (): void {
    config()->set('lifna.plans.billing_enabled', true);
    config()->set('lifna.plans.prices_confirmed', true);
    config()->set('lifna.plans.moves_enabled', true);
    config()->set('lifna.plans.tax_mode', 'vat_rate');
    foreach (['starter', 'professional', 'agency'] as $key) {
        config()->set("lifna.plans.tiers.{$key}.stripe_price_id", "price_{$key}");
    }
    $this->gateway = new FakeSubscriptionGateway;
    app()->instance(SubscriptionGateway::class, $this->gateway);
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $this->admin = User::factory()->create(['account_type' => 'admin']);
    $this->admin->assignRole('admin');
    $this->customer = User::factory()->create();
    // Set up while billing is off, as it was for every customer who predates it.
    config()->set('lifna.plans.billing_enabled', false);
    $this->server = app(PodEnrolmentService::class)->register('own-01', userId: $this->customer->id);
    $this->server->update(['status' => 'active']);
    $this->site = Site::factory()->create(['user_id' => $this->customer->id, 'server_id' => $this->server->id, 'billing_status' => 'active']);
    Environment::factory()->create(['site_id' => $this->site->id, 'server_id' => $this->server->id]);
    config()->set('lifna.plans.billing_enabled', true);
    $this->moves = app(OlderPlanMove::class);
});

/** @return array<string, bool> */
function moveSteps(User $user): array
{
    return array_column(app(OlderPlanMove::class)->preview($user)['steps'], 'done', 'key');
}

test('a preview compares both prices and changes nothing', function (): void {
    $before = [Workspace::count(), $this->server->fresh()->workspace_id, $this->site->fresh()->billing_status];
    $preview = $this->moves->preview($this->customer);

    expect($preview['beforePence'])->toBe(2500)
        ->and($preview['afterPence'])->toBe(1500)
        ->and($preview['plan']?->key)->toBe('starter')
        ->and($preview['opened'])->toBeFalse()
        ->and([Workspace::count(), $this->server->fresh()->workspace_id, $this->site->fresh()->billing_status])->toBe($before)
        ->and($this->gateway->calls)->toBe([]);
});

test('a site on shared hosting needs a server before it can move', function (): void {
    $shared = Site::factory()->create(['user_id' => $this->customer->id, 'billing_status' => 'active']);
    Environment::factory()->create(['site_id' => $shared->id, 'server_id' => null]);

    expect(moveSteps($this->customer)['servers'])->toBeFalse()
        ->and($this->moves->preview($this->customer)['afterPence'])->toBeNull();
});

test('a customer with an overdue payment is not ready', function (): void {
    $this->site->update(['billing_status' => 'past_due']);

    expect(moveSteps($this->customer)['nothing_due'])->toBeFalse();
});

test('a move cannot open without the customer’s agreement or while moves are off', function (): void {
    expect(fn () => $this->moves->open($this->customer, $this->admin))->toThrow(WorkspaceBillingException::class, 'The customer agrees');

    $this->moves->recordAgreement($this->customer, $this->admin, 'Email');
    config()->set('lifna.plans.moves_enabled', false);

    expect(fn () => $this->moves->open($this->customer, $this->admin))->toThrow(WorkspaceBillingException::class, 'switched off');
});

test('opening a move is recorded once and leaves the older plan alone', function (): void {
    $this->moves->recordAgreement($this->customer, $this->admin, 'Email');
    $this->moves->recordAgreement($this->customer, $this->admin, 'Email again');
    $workspace = $this->moves->open($this->customer, $this->admin);
    $this->moves->open($this->customer, $this->admin);

    expect($workspace->billingEvents()->where('type', 'move_agreed')->count())->toBe(1)
        ->and($workspace->billingEvents()->where('type', 'move_opened')->count())->toBe(1)
        ->and($this->site->fresh()->billing_status)->toBe('active');
    $this->actingAs($this->customer)->get(route('workspace.subscription'))->assertOk()->assertSee('Your move to a workspace plan is ready')->assertDontSee('free for');
    config()->set('lifna.plans.trial.card_required', false);
    expect(fn () => app(WorkspaceSubscriptions::class)->startTrial($workspace->fresh(), app(PlanCatalogue::class)->onSale()[0], $this->customer))
        ->toThrow(WorkspaceBillingException::class, 'moving from a per-site plan');
});

test('starting the new plan finishes the move', function (): void {
    $this->moves->recordAgreement($this->customer, $this->admin, 'Email');
    $workspace = $this->moves->open($this->customer, $this->admin);
    $workspace->update(['stripe_id' => 'cus_ws']);
    app(WorkspaceSubscriptions::class)->sync($this->gateway->put('sub_1', ['priceId' => 'price_starter', 'pricePence' => 1000]));

    expect($this->site->fresh()->billing_status)->toBe('server')
        ->and($workspace->fresh()->moving_user_id)->toBeNull()
        ->and($this->moves->customers()->modelKeys())->not->toContain($this->customer->id);
});

test('servers a person holds move into the team their sites are in', function (): void {
    $team = Team::create(['name' => 'Studio', 'slug' => 'studio']);
    $team->members()->attach($this->customer, ['role' => TeamRole::Owner->value]);
    $this->site->update(['team_id' => $team->id]);
    $this->moves->recordAgreement($this->customer, $this->admin, 'Call');
    $workspace = $this->moves->open($this->customer, $this->admin);

    expect($workspace->team_id)->toBe($team->id)
        ->and(Server::findOrFail($this->server->id)->workspace_id)->toBe($workspace->id);
});

test('the command only previews unless told to apply, and never in bulk', function (): void {
    $this->artisan('lifna:move-older-plan')->assertSuccessful();
    $this->artisan('lifna:move-older-plan', ['--apply' => true])->assertExitCode(2);
    $this->artisan('lifna:move-older-plan', ['email' => $this->customer->email])->expectsOutputToContain('Nothing was changed')->assertSuccessful();
    $this->artisan('lifna:move-older-plan', ['email' => $this->customer->email, '--apply' => true, '--by' => $this->customer->email])->assertExitCode(2);

    expect(Workspace::whereNotNull('moving_user_id')->count())->toBe(0);
});

test('only admins see workspaces and older plans', function (): void {
    $workspace = Workspace::forUser($this->customer);
    foreach ([route('admin.workspaces'), route('admin.workspaces.show', $workspace), route('admin.older-plans'), route('admin.older-plans.show', $this->customer)] as $url) {
        $this->actingAs($this->customer)->get($url)->assertForbidden();
        $this->actingAs($this->admin)->get($url)->assertOk();
    }
});

test('an admin can agree terms for one workspace, with a reason', function (): void {
    $workspace = Workspace::forUser($this->customer);
    $url = route('admin.workspaces.terms', $workspace);

    $this->actingAs($this->admin)->put($url, ['servers' => 8])->assertSessionHasErrors('reason');
    $this->actingAs($this->admin)->put($url, ['price' => 40, 'reason' => 'Deal'])->assertSessionHasErrors('stripe_price_id');
    $this->actingAs($this->customer)->put($url, ['servers' => 8, 'reason' => 'Mine'])->assertForbidden();
    $this->actingAs($this->admin)->put($url, ['servers' => 8, 'reason' => 'Deal'])->assertSessionHasNoErrors();

    expect($workspace->fresh())->approved_servers->toBe(8)->approved_by_id->toBe($this->admin->id)
        ->and($workspace->billingEvents()->where('type', 'terms_agreed')->count())->toBe(1);
});
