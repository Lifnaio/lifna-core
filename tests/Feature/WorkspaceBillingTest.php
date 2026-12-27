<?php

declare(strict_types=1);

use App\Enums\TeamRole;
use App\Enums\WorkspaceBillingState as State;
use App\Exceptions\WorkspaceBillingException;
use App\Models\Agency;
use App\Models\BillingDeal;
use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceSubscription;
use App\Notifications\ServerOrderedNotification;
use App\Notifications\WorkspaceBillingNotification;
use App\Services\Billing\PlanCatalogue;
use App\Services\Billing\Workspaces\SubscriptionGateway;
use App\Services\Billing\Workspaces\WorkspaceBilling;
use App\Services\Billing\Workspaces\WorkspaceSubscriptions;
use App\Services\BillingDealService;
use App\Services\DeploymentService;
use App\Services\EnvironmentService;
use App\Services\Infrastructure\PodHostService;
use App\Services\Infrastructure\ServerOrderService;
use App\Services\PodEnrolmentService;
use App\Services\TeamService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Notification;
use Tests\Support\FakeSubscriptionGateway;

beforeEach(function (): void {
    config()->set('lifna.plans.billing_enabled', true);
    config()->set('lifna.plans.prices_confirmed', true);
    config()->set('lifna.plans.tax_mode', 'vat_rate');
    config()->set('lifna.plans.trial', ['days' => 14, 'card_required' => false]);
    foreach (['starter', 'professional', 'agency'] as $key) {
        config()->set("lifna.plans.tiers.{$key}.stripe_price_id", "price_{$key}");
    }
    $this->gateway = new FakeSubscriptionGateway;
    app()->instance(SubscriptionGateway::class, $this->gateway);
    $this->user = User::factory()->create();
    $this->workspace = Workspace::forUser($this->user);
});

/** @param array<string, mixed> $state */
function subscribe(Workspace $workspace, string $plan = 'professional', array $state = [], string $id = 'sub_1'): WorkspaceSubscription
{
    $workspace->update(['stripe_id' => 'cus_ws']);
    $gateway = app(SubscriptionGateway::class);
    assert($gateway instanceof FakeSubscriptionGateway);
    $pence = app(PlanCatalogue::class)->find($plan)?->pricePence;

    return app(WorkspaceSubscriptions::class)->sync($gateway->put($id, ['priceId' => "price_{$plan}", 'pricePence' => $pence, ...$state]));
}

function addServers(User $user, int $count): void
{
    foreach (range(1, $count) as $n) {
        app(PodEnrolmentService::class)->register("server-{$n}", userId: $user->id);
    }
}

function stripeEvent(string $type, array $object, string $id = 'evt_1'): Illuminate\Testing\TestResponse
{
    config()->set('cashier.webhook.secret', 'whsec_test');
    $body = json_encode(['id' => $id, 'type' => $type, 'data' => ['object' => $object]], JSON_THROW_ON_ERROR);
    $time = time();

    return test()->call('POST', '/stripe/webhook', server: [
        'HTTP_STRIPE_SIGNATURE' => "t={$time},v1=" . hash_hmac('sha256', "{$time}.{$body}", 'whsec_test'), 'CONTENT_TYPE' => 'application/json',
    ], content: $body);
}

test('nothing is limited while workspace billing is off', function (): void {
    config()->set('lifna.plans.billing_enabled', false);
    addServers($this->user, 3);

    expect(app(WorkspaceBilling::class)->state($this->workspace))->toBe(State::NotApplied)
        ->and(app(WorkspaceBilling::class)->serverLimit($this->workspace))->toBeNull()
        ->and($this->workspace->servers()->count())->toBe(3);
});

test('each plan takes its servers and refuses the next one', function (string $plan, int $servers): void {
    subscribe($this->workspace, $plan);
    addServers($this->user, $servers);

    expect(fn () => addServers($this->user, 1))->toThrow(WorkspaceBillingException::class, 'You can still add sites')
        ->and($this->workspace->servers()->count())->toBe($servers);
})->with([['starter', 1], ['professional', 5], ['agency', 15]]);

test('a server needs a plan first', function (): void {
    expect(fn () => addServers($this->user, 1))->toThrow(WorkspaceBillingException::class, 'Choose a plan')
        ->and(Server::where('user_id', $this->user->id)->exists())->toBeFalse();
});

test('servers being created and offline ones hold a place, and removing one frees it', function (): void {
    subscribe($this->workspace, 'starter');
    addServers($this->user, 1);
    $server = $this->workspace->servers()->sole();
    expect($server->status)->toBe('pending');

    $server->update(['status' => 'offline']);
    expect(app(WorkspaceBilling::class)->newServerRefusal($this->workspace))->toContain('Starter covers one server');

    app(PodEnrolmentService::class)->revoke($server);
    addServers($this->user, 1);
    expect(app(WorkspaceBilling::class)->serversUsed($this->workspace))->toBe(1)
        // A removed server can't slip back in past the limit.
        ->and(fn () => $server->update(['status' => 'active', 'revoked_at' => null]))->toThrow(WorkspaceBillingException::class);
});

test('a full workspace keeps every existing server working', function (): void {
    addServersWithoutLimit($this->user, 3);
    subscribe($this->workspace, 'starter');

    $server = $this->workspace->servers()->firstOrFail();
    $server->update(['status' => 'active', 'last_heartbeat_at' => now()]);
    expect($server->fresh()?->status)->toBe('active')
        ->and(app(WorkspaceBilling::class)->changeRefusal($this->workspace))->toBeNull();
});

function addServersWithoutLimit(User $user, int $count): void
{
    config()->set('lifna.plans.billing_enabled', false);
    addServers($user, $count);
    config()->set('lifna.plans.billing_enabled', true);
}

test('a server of an agency counts in its owner\'s own workspace', function (): void {
    $agency = Agency::factory()->create(['owner_id' => $this->user->id]);
    subscribe($this->workspace, 'starter');

    expect(app(PodEnrolmentService::class)->register('agency-1', agencyId: $agency->id)->workspace_id)->toBe($this->workspace->id);
});

test('an approved allowance replaces the plan\'s', function (): void {
    subscribe($this->workspace, 'starter');
    $this->workspace->update(['approved_servers' => 3]);
    addServers($this->user, 3);

    expect(fn () => addServers($this->user, 1))->toThrow(WorkspaceBillingException::class);
});

test('a price or allowance changed later leaves a running plan as it was sold', function (): void {
    $subscription = subscribe($this->workspace);
    config()->set('lifna.plans.tiers.professional.price_pence', 9900);
    config()->set('lifna.plans.tiers.professional.servers', 2);
    config()->set('lifna.plans.tiers.professional.stripe_price_id', 'price_new');
    config()->set('lifna.plans.tiers.professional.previous_stripe_price_ids', 'price_professional');
    app(WorkspaceSubscriptions::class)->sync($this->gateway->retrieve('sub_1'));

    expect($subscription->refresh()->only('price_pence', 'servers', 'plan_key'))->toBe(['price_pence' => 3500, 'servers' => 5, 'plan_key' => 'professional']);
});

test('people still on the per-site plan are not limited or asked to choose', function (): void {
    Site::factory()->for($this->user)->create(['billing_status' => 'active']);
    addServers($this->user, 2);

    expect(app(WorkspaceBilling::class)->state($this->workspace))->toBe(State::NotApplied);
});

test('a trial without a card starts once, ends by itself and charges nothing', function (): void {
    $starter = app(PlanCatalogue::class)->find('starter');
    app(WorkspaceSubscriptions::class)->startTrial($this->workspace, $starter, $this->user);
    expect(app(WorkspaceBilling::class)->state($this->workspace))->toBe(State::Trial);

    $this->travel(15)->days();
    expect(app(WorkspaceBilling::class)->state($this->workspace))->toBe(State::Grace);
    $this->travel(14)->days();
    expect(app(WorkspaceBilling::class)->state($this->workspace))->toBe(State::Paused)
        ->and($this->gateway->calls)->toBe([])
        ->and(fn () => app(WorkspaceSubscriptions::class)->startTrial($this->workspace, $starter, $this->user))->toThrow(WorkspaceBillingException::class);
});

test('the same mailbox can\'t have a second trial in another workspace or account', function (): void {
    $service = app(WorkspaceSubscriptions::class);
    $starter = app(PlanCatalogue::class)->find('starter');
    $this->user->update(['email' => 'ava@example.com']);
    $service->startTrial($this->workspace, $starter, $this->user);

    $team = app(TeamService::class)->create($this->user, 'Second');
    $again = User::factory()->create(['email' => 'Ava+two@example.com']);

    expect($service->trialRefusal(Workspace::forTeam($team), $this->user))->toContain('already had a trial')
        ->and($service->trialRefusal(Workspace::forUser($again), $again))->toContain('already had a trial')
        ->and($service->trialRefusal(Workspace::forUser($new = User::factory()->create(['email_verified_at' => null])), $new))->toContain('Confirm your email');
});

test('checkout stays closed until prices, VAT and the switch are all set', function (string $key, mixed $value): void {
    config()->set($key, $value);

    expect(fn () => app(WorkspaceSubscriptions::class)->checkout($this->workspace, app(PlanCatalogue::class)->find('starter'), $this->user, '/a', '/b'))
        ->toThrow(WorkspaceBillingException::class)
        ->and($this->gateway->calls)->toBe([]);
})->with([['lifna.plans.prices_confirmed', false], ['lifna.plans.billing_enabled', false], ['lifna.plans.tax_mode', null], ['lifna.plans.tiers.starter.stripe_price_id', null]]);

test('checkout refuses a plan too small for the servers, and a second plan', function (): void {
    addServersWithoutLimit($this->user, 3);
    $service = app(WorkspaceSubscriptions::class);
    $plans = app(PlanCatalogue::class);

    expect(fn () => $service->checkout($this->workspace, $plans->find('starter'), $this->user, '/a', '/b'))->toThrow(WorkspaceBillingException::class, 'Remove 2 servers')
        ->and($service->checkout($this->workspace, $plans->find('professional'), $this->user, '/a', '/b'))->toStartWith('https://checkout.stripe.com');
    subscribe($this->workspace);
    expect(fn () => $service->checkout($this->workspace, $plans->find('agency'), $this->user, '/a', '/b'))->toThrow(WorkspaceBillingException::class, 'already has a plan');
});

test('paying during a trial replaces it', function (): void {
    app(WorkspaceSubscriptions::class)->startTrial($this->workspace, app(PlanCatalogue::class)->find('starter'), $this->user);
    subscribe($this->workspace);

    expect($this->workspace->subscription()?->plan_key)->toBe('professional')
        ->and(app(WorkspaceBilling::class)->state($this->workspace))->toBe(State::Active);
});

test('moving up is charged now, at the amount that was shown', function (): void {
    subscribe($this->workspace);
    $service = app(WorkspaceSubscriptions::class);
    $agency = app(PlanCatalogue::class)->find('agency');
    $preview = $service->preview($this->workspace, $agency, $this->user);

    expect($preview?->dueNowPence)->toBe(2258)
        ->and(fn () => $service->change($this->workspace, $agency, $this->user, now()->subHour()->getTimestamp()))->toThrow(WorkspaceBillingException::class, 'Check the amount again');
    $service->change($this->workspace, $agency, $this->user, $preview->prorationDate);
    expect(app(WorkspaceBilling::class)->serverLimit($this->workspace))->toBe(15)
        ->and($this->gateway->calls)->toBe(['now:price_agency']);
});

test('a declined card leaves the plan as it was', function (): void {
    subscribe($this->workspace);
    $this->gateway->failure = new RuntimeException('card_declined');

    expect(fn () => app(WorkspaceSubscriptions::class)->change($this->workspace, app(PlanCatalogue::class)->find('agency'), $this->user, now()->getTimestamp()))->toThrow(RuntimeException::class)
        ->and($this->workspace->subscription()?->plan_key)->toBe('professional');
});

test('moving down waits for renewal and needs the servers to fit', function (): void {
    addServersWithoutLimit($this->user, 2);
    subscribe($this->workspace);
    $service = app(WorkspaceSubscriptions::class);
    $starter = app(PlanCatalogue::class)->find('starter');
    expect(fn () => $service->change($this->workspace, $starter, $this->user))->toThrow(WorkspaceBillingException::class, 'Remove 1 server first');

    app(PodEnrolmentService::class)->revoke($this->workspace->servers()->firstOrFail());
    $service->change($this->workspace, $starter, $this->user);
    $subscription = $this->workspace->subscription();
    expect($subscription?->plan_key)->toBe('professional')
        ->and($subscription?->next_plan_key)->toBe('starter')
        ->and($this->gateway->calls)->toBe(['renewal:price_starter'])
        // No room for a server that would have to go again at renewal.
        ->and(fn () => addServers($this->user, 1))->toThrow(WorkspaceBillingException::class);

    // A late event before renewal changes nothing.
    $service->sync($this->gateway->retrieve('sub_1'));
    expect($this->workspace->subscription()?->plan_key)->toBe('professional');

    $this->travelTo($subscription->next_plan_at->copy()->addMinute());
    $service->sync($this->gateway->put('sub_1', ['periodEndsAt' => now()->addMonth()]));
    expect($this->workspace->subscription()?->only('plan_key', 'next_plan_key', 'servers'))->toBe(['plan_key' => 'starter', 'next_plan_key' => null, 'servers' => 1]);
});

test('a booked move down can be dropped', function (): void {
    subscribe($this->workspace);
    $service = app(WorkspaceSubscriptions::class);
    $service->change($this->workspace, app(PlanCatalogue::class)->find('starter'), $this->user);
    $service->keepCurrentPlan($this->workspace, $this->user);

    expect($this->workspace->subscription()?->only('plan_key', 'next_plan_key', 'stripe_price_id'))->toBe(['plan_key' => 'professional', 'next_plan_key' => null, 'stripe_price_id' => 'price_professional'])
        ->and($this->gateway->calls)->toBe(['renewal:price_starter', 'renewal:price_professional']);
});

test('a cancelled plan runs to its end, and can be kept until then', function (): void {
    subscribe($this->workspace);
    $service = app(WorkspaceSubscriptions::class);
    $service->cancel($this->workspace, $this->user);
    expect($this->workspace->subscription()?->cancels_at)->not->toBeNull()
        ->and(app(WorkspaceBilling::class)->state($this->workspace))->toBe(State::Active);
    $service->resume($this->workspace, $this->user);
    expect($this->workspace->subscription()?->cancels_at)->toBeNull();
});

test('only owners and admins change the plan, and only an owner cancels it', function (): void {
    $team = app(TeamService::class)->create($this->user, 'Studio');
    $workspace = Workspace::forTeam($team);
    subscribe($workspace);
    $service = app(WorkspaceSubscriptions::class);
    $agency = app(PlanCatalogue::class)->find('agency');
    $people = collect(TeamRole::cases())->mapWithKeys(function (TeamRole $role) use ($team): array {
        $team->members()->attach($person = User::factory()->create(), ['role' => $role]);

        return [$role->value => $person];
    });

    foreach (['developer', 'viewer'] as $role) {
        expect(fn () => $service->preview($workspace, $agency, $people[$role]))->toThrow(AuthorizationException::class);
    }
    expect(fn () => $service->preview($workspace, $agency, User::factory()->create()))->toThrow(AuthorizationException::class)
        ->and($service->preview($workspace, $agency, $people['admin']))->not->toBeNull()
        ->and(fn () => $service->cancel($workspace, $people['admin']))->toThrow(AuthorizationException::class)
        ->and($service->cancel($workspace, $people['owner'])->cancels_at)->not->toBeNull();
});

test('after the grace period only changes pause', function (): void {
    $server = Server::factory()->create(['user_id' => null]);
    $site = Site::factory()->for($this->user)->create(['billing_status' => 'server']);
    $env = Environment::factory()->for($site)->create(['deploy_mode' => 'auto', 'server_id' => $server->id]);
    subscribe($this->workspace, 'professional', ['status' => 'past_due']);
    $billing = app(WorkspaceBilling::class);

    expect($billing->state($this->workspace))->toBe(State::Grace)
        ->and($env->fresh()?->holdsAutomaticDeploys())->toBeFalse();

    $this->travel(15)->days();
    expect($billing->state($this->workspace))->toBe(State::Paused)
        ->and(app(DeploymentService::class)->deploy($site, $env->refresh(), 'main', trigger: 'auto')->status)->toBe('queued')
        ->and(fn () => app(EnvironmentService::class)->createPreviewEnvironment($site, 'feature'))->toThrow(WorkspaceBillingException::class, 'Sites you already have keep running')
        ->and($site->fresh()?->billing_status)->toBe('server')
        ->and($env->fresh()?->status)->toBe($env->status);

    subscribe($this->workspace, 'professional', ['status' => 'active']);
    expect($billing->state($this->workspace))->toBe(State::Active)
        ->and($env->fresh()?->holdsAutomaticDeploys())->toBeFalse();
});

test('a new site is refused while changes are paused', function (): void {
    subscribe($this->workspace, 'professional', ['status' => 'past_due']);
    $this->travel(15)->days();

    $this->actingAs($this->user)->postJson(route('sites.store'), ['name' => 'New', 'slug' => 'new-site', 'type' => 'new'])
        ->assertStatus(402)->assertJsonPath('reason', 'paused');
    expect(Site::where('slug', 'new-site')->exists())->toBeFalse();
});

test('a site on the per-site plan is never paused by a workspace plan', function (): void {
    $legacy = Site::factory()->for($this->user)->create(['billing_status' => 'active']);
    subscribe($this->workspace, 'professional', ['status' => 'past_due']);
    $this->travel(15)->days();

    expect(app(WorkspaceBilling::class)->pausesAutomaticDeploys($legacy))->toBeFalse();
});

test('a repeated or late event leads to the state Stripe has now', function (): void {
    Notification::fake();
    subscribe($this->workspace);
    $object = ['id' => 'in_1', 'customer' => 'cus_ws', 'subscription' => 'sub_1'];
    $this->gateway->put('sub_1', ['status' => 'past_due']);

    stripeEvent('invoice.payment_failed', $object)->assertOk();
    stripeEvent('invoice.payment_failed', $object)->assertOk();
    Notification::assertSentToTimes($this->user, WorkspaceBillingNotification::class, 1);
    expect(app(WorkspaceBilling::class)->state($this->workspace))->toBe(State::Grace);

    // Paid since; the older "updated" event still says past due but only Stripe's answer counts.
    $this->gateway->put('sub_1', ['status' => 'active']);
    stripeEvent('customer.subscription.updated', ['id' => 'sub_1', 'customer' => 'cus_ws', 'status' => 'past_due'], 'evt_0')->assertOk();
    expect(app(WorkspaceBilling::class)->state($this->workspace))->toBe(State::Active);
});

test('an event that fails part way is handled when Stripe sends it again', function (): void {
    subscribe($this->workspace);
    $this->gateway->failure = new RuntimeException('Stripe is down');
    $object = ['id' => 'sub_1', 'customer' => 'cus_ws'];
    stripeEvent('customer.subscription.deleted', $object)->assertServerError();

    $this->gateway->failure = null;
    $this->gateway->put('sub_1', ['status' => 'canceled', 'endedAt' => now()]);
    stripeEvent('customer.subscription.deleted', $object)->assertOk();
    expect($this->workspace->subscription()?->ended_at)->not->toBeNull();
});

test('an unsigned or badly signed event changes nothing', function (?string $secret): void {
    subscribe($this->workspace);
    $this->gateway->put('sub_1', ['status' => 'canceled', 'endedAt' => now()]);
    $body = ['id' => 'evt_x', 'type' => 'customer.subscription.deleted', 'data' => ['object' => ['id' => 'sub_1', 'customer' => 'cus_ws']]];

    config()->set('cashier.webhook.secret', $secret);
    $this->postJson('/stripe/webhook', $body, ['Stripe-Signature' => 't=1,v1=bad'])->assertForbidden();
    expect($this->workspace->subscription()?->ended_at)->toBeNull();
})->with(['no secret set' => [null], 'wrong signature' => ['whsec_test']]);

test('a workspace plan never becomes the person\'s per-site subscription, and per-site events never touch the plan', function (): void {
    $this->user->forceFill(['stripe_id' => 'cus_person'])->save();
    $site = Site::factory()->for($this->user)->create(['billing_status' => 'active']);
    subscribe($this->workspace);

    stripeEvent('customer.subscription.created', ['id' => 'sub_1', 'customer' => 'cus_ws'])->assertOk();
    expect($this->user->subscriptions()->count())->toBe(0);

    stripeEvent('invoice.payment_failed', ['customer' => 'cus_person', 'amount_due' => 2500], 'evt_2')->assertOk();
    expect($site->fresh()?->billing_status)->toBe('past_due')
        ->and(app(WorkspaceBilling::class)->state($this->workspace))->toBe(State::Active);
});

test('an unknown Stripe price is refused rather than guessed', function (): void {
    $this->workspace->update(['stripe_id' => 'cus_ws']);

    expect(fn () => app(WorkspaceSubscriptions::class)->sync($this->gateway->put('sub_9', ['priceId' => 'price_other'])))->toThrow(RuntimeException::class, 'not one of Lifna');
});

test('reminders go out once each, and never after payment', function (): void {
    Notification::fake();
    subscribe($this->workspace, 'professional', ['status' => 'past_due']);
    foreach ([0, 3, 3, 7, 12, 15, 16] as $day) {
        $this->travelTo($this->workspace->subscription()->past_due_since->copy()->addDays($day)->addHour());
        $this->artisan('lifna:workspace-billing')->assertSuccessful();
    }
    // Days 3, 7 and 12, then once when changes pause.
    Notification::assertSentToTimes($this->user, WorkspaceBillingNotification::class, 4);

    $this->gateway->put('sub_1', ['status' => 'active']);
    $this->travel(5)->days();
    $this->artisan('lifna:workspace-billing')->assertSuccessful();
    Notification::assertSentToTimes($this->user, WorkspaceBillingNotification::class, 4);
});

test('the end of a trial is announced once', function (): void {
    Notification::fake();
    app(WorkspaceSubscriptions::class)->startTrial($this->workspace, app(PlanCatalogue::class)->find('starter'), $this->user);
    foreach ([5, 11, 12] as $day) {
        $this->travelTo($this->workspace->subscription()->trial_ends_at->copy()->subDays(14 - $day)->addMinute());
        $this->artisan('lifna:workspace-billing')->assertSuccessful();
    }
    Notification::assertSentToTimes($this->user, WorkspaceBillingNotification::class, 1);
});

test('a team with a running plan or servers can\'t be deleted', function (): void {
    $team = app(TeamService::class)->create($this->user, 'Studio');
    subscribe(Workspace::forTeam($team));

    expect(fn () => app(TeamService::class)->delete($team, $this->user))->toThrow(InvalidArgumentException::class, 'Cancel the team');
    expect(Team::whereKey($team->id)->exists())->toBeTrue();
});

function giveAccountDeal(User|Team $account, array $terms): BillingDeal
{
    return app(BillingDealService::class)->give($account, $terms + ['reason' => 'Test deal'], User::factory()->create(['account_type' => 'admin']));
}

function orderedServer(User $user, int $pence): Server
{
    return Server::factory()->create([
        'name' => 'server-1', 'user_id' => $user->id, 'workspace_id' => Workspace::forUser($user)->id, 'status' => 'pending', 'provider' => 'hetzner', 'ordered_at' => now(),
        'provider_server_type' => 'cx33', 'provider_location' => 'fsn1', 'monthly_price_pence' => $pence,
    ]);
}

test('a customer\'s discount goes on their plan, shows in the price and comes off when it ends', function (): void {
    $subscription = subscribe($this->workspace);
    $deal = giveAccountDeal($this->user, ['kind' => 'percent', 'percent_off' => 20]);

    expect($this->gateway->calls)->toBe(['discount:lifna_percent_20'])
        ->and($subscription->refresh()->stripe_coupon_id)->toBe('lifna_percent_20');
    $this->actingAs($this->user)->get(route('workspace.overview'))->assertOk()->assertSee('£28.00')->assertSee('20% off');

    app(BillingDealService::class)->end($deal, null);
    expect($this->gateway->calls)->toBe(['discount:lifna_percent_20', 'discount:none'])
        ->and($subscription->refresh()->stripe_coupon_id)->toBeNull();
});

test('a team\'s discount goes on the team\'s plan and not on its owner\'s', function (): void {
    $team = app(TeamService::class)->create($this->user, 'Studio');
    $workspace = Workspace::forTeam($team);
    $subscription = subscribe($workspace, id: 'sub_team');
    giveAccountDeal($team, ['kind' => 'free']);

    expect($subscription->refresh()->stripe_coupon_id)->toBe('lifna_percent_100')
        ->and(app(App\Services\BillingDealResolver::class)->forWorkspace($this->workspace))->toBeNull();
});

test('a discount Stripe refused is tried again on the next update', function (): void {
    $subscription = subscribe($this->workspace);
    $this->gateway->failure = new RuntimeException('Stripe is down');
    giveAccountDeal($this->user, ['kind' => 'fixed', 'amount_off_pence' => 500]);
    expect($subscription->refresh()->stripe_coupon_id)->toBeNull();

    $this->gateway->failure = null;
    app(WorkspaceSubscriptions::class)->sync($this->gateway->retrieve('sub_1'));
    expect($subscription->refresh()->stripe_coupon_id)->toBe('lifna_discount_500_gbp');
});

test('giving a customer on a workspace plan a discount leaves how their sites are billed alone', function (): void {
    subscribe($this->workspace);
    $site = Site::factory()->for($this->user)->create(['billing_status' => 'server']);
    giveAccountDeal($this->user, ['kind' => 'free']);

    expect($site->refresh()->billing_status)->toBe('server')
        ->and(app(WorkspaceBilling::class)->state($this->workspace))->toBe(State::Active);
});

test('an order waits for an admin, who is emailed, until a limit is set and the plan is paid', function (int $limit, string $status, int $pence, bool $created): void {
    Notification::fake();
    $admin = User::factory()->create(['account_type' => 'admin'])->assignRole(Spatie\Permission\Models\Role::findOrCreate('admin', 'web'));
    config()->set('lifna.dedicated.auto_create_limit_pence', $limit);
    subscribe($this->workspace, state: ['status' => $status]);
    $server = orderedServer($this->user, $pence);
    $hosts = $this->mock(PodHostService::class);
    $created ? $hosts->shouldReceive('approve')->once()->with($server) : $hosts->shouldNotReceive('approve');

    expect(app(ServerOrderService::class)->placed($server, $this->workspace))->toBe($created);
    Notification::assertSentTo($admin, ServerOrderedNotification::class, fn (ServerOrderedNotification $sent): bool => ($sent->waitsBecause === null) === $created
        && str_contains((string) $sent->toMail($admin)->subject, $created ? 'Creating a server' : 'Confirm a server order'));
})->with([
    'no limit set' => [0, 'active', 2000, false],
    'paid and within the limit' => [10000, 'active', 2000, true],
    'on a trial with a card' => [10000, 'trialing', 2000, true],
    'payment failed' => [10000, 'past_due', 2000, false],
    'over the limit' => [10000, 'active', 10001, false],
]);

test('an order that could not be created automatically is left for an admin', function (): void {
    Notification::fake();
    $admin = User::factory()->create(['account_type' => 'admin'])->assignRole(Spatie\Permission\Models\Role::findOrCreate('admin', 'web'));
    config()->set('lifna.dedicated.auto_create_limit_pence', 10000);
    subscribe($this->workspace);
    $server = orderedServer($this->user, 2000);
    $this->mock(PodHostService::class)->shouldReceive('approve')->andThrow(new RuntimeException('Sold out in fsn1'));

    expect(app(ServerOrderService::class)->placed($server, $this->workspace))->toBeFalse();
    Notification::assertSentTo($admin, ServerOrderedNotification::class, fn (ServerOrderedNotification $sent): bool => str_contains((string) $sent->waitsBecause, 'Sold out in fsn1'));
});

test('a trial with a card goes through checkout on any plan, and happens once', function (): void {
    config()->set('lifna.plans.trial.card_required', true);
    $service = app(WorkspaceSubscriptions::class);
    $professional = app(PlanCatalogue::class)->find('professional');
    $service->checkout($this->workspace, $professional, $this->user, '/a', '/b');
    expect($this->gateway->calls)->toBe(['checkout:professional:14:launch3']);

    subscribe($this->workspace, state: ['status' => 'trialing', 'trialEndsAt' => now()->addDays(14)]);
    app(WorkspaceSubscriptions::class)->sync($this->gateway->retrieve('sub_1'));
    $again = Workspace::forTeam(app(TeamService::class)->create($this->user, 'Second'));

    expect(app(WorkspaceBilling::class)->state($this->workspace))->toBe(State::Trial)
        ->and($service->trialRefusal($again, $this->user))->toContain('already had a trial');
    $service->checkout($again, $professional, $this->user, '/a', '/b');
    expect($this->gateway->calls)->toContain('checkout:professional:0');
});

test('a team\'s trial with a card counts as its owner\'s', function (): void {
    config()->set('lifna.plans.trial.card_required', true);
    $workspace = Workspace::forTeam(app(TeamService::class)->create($this->user, 'Studio'));
    subscribe($workspace, state: ['status' => 'trialing', 'trialEndsAt' => now()->addDays(14)]);

    expect(app(WorkspaceSubscriptions::class)->trialRefusal($this->workspace, $this->user))->toContain('already had a trial');
});

test('an order on a trial without a card always waits for an admin', function (): void {
    config()->set('lifna.dedicated.auto_create_limit_pence', 10000);
    app(WorkspaceSubscriptions::class)->startTrial($this->workspace, app(PlanCatalogue::class)->find('starter'), $this->user);

    expect(app(ServerOrderService::class)->waitsBecause(orderedServer($this->user, 2000), $this->workspace))->toContain('card on file');
});

test('a failed payment for servers is emailed and leaves the plan alone', function (): void {
    Notification::fake();
    subscribe($this->workspace, state: ['status' => 'trialing', 'trialEndsAt' => now()->addDays(14)]);
    $invoice = ['id' => 'in_1', 'customer' => 'cus_ws', 'subscription' => null, 'metadata' => ['lifna_server_invoice_id' => '7']];
    stripeEvent('invoice.payment_failed', $invoice)->assertOk();
    stripeEvent('invoice.payment_failed', $invoice)->assertOk();

    Notification::assertSentToTimes($this->user, WorkspaceBillingNotification::class, 1);
    expect(app(WorkspaceBilling::class)->state($this->workspace))->toBe(State::Trial);
});

test('a new customer gets the launch price at checkout, and nobody else does', function (): void {
    config()->set('lifna.plans.trial', ['days' => 14, 'card_required' => true]);
    $checkout = fn (Workspace $workspace): string => app(WorkspaceSubscriptions::class)->checkout($workspace, app(PlanCatalogue::class)->find('starter'), $this->user, 'https://a', 'https://b');

    $checkout($this->workspace);
    expect($this->gateway->calls)->toBe(['checkout:starter:14:launch3']);

    subscribe($this->workspace, 'starter', ['status' => 'canceled', 'endedAt' => now()]);
    $team = app(TeamService::class)->create($this->user, 'Second team');
    $this->gateway->calls = [];
    $checkout($this->workspace);
    $checkout(Workspace::forTeam($team));
    expect($this->gateway->calls)->toHaveCount(2)->each->not->toContain('launch');
});

test('an account with its own discount does not get the launch price as well', function (): void {
    giveAccountDeal($this->user, ['kind' => 'percent', 'percent_off' => 20]);

    expect(app(WorkspaceSubscriptions::class)->launchMonths($this->workspace))->toBe(0);
});

test('the launch price covers three payments after the trial and says what comes next', function (): void {
    $this->travelTo('2027-01-04 10:00');
    $trialEnds = now()->addDays(14);
    $subscription = subscribe($this->workspace, 'starter', ['status' => 'trialing', 'trialEndsAt' => $trialEnds, 'periodEndsAt' => $trialEnds, 'launchMonths' => 3]);

    expect($subscription->launch_ends_at?->toDateString())->toBe('2027-04-18')
        ->and($this->gateway->calls)->toBe(['launch:3']);
    $this->actingAs($this->user)->get(route('workspace.overview'))->assertOk()
        ->assertSee('£10 a month from 18 Jan 2027')->assertSee('It is £15 a month from 18 Apr 2027')->assertSee('Launch price');

    // Reading it again from Stripe changes nothing.
    subscribe($this->workspace, 'starter', ['launchMonths' => 3]);
    expect($this->gateway->calls)->toBe(['launch:3']);

    $this->travelTo('2027-04-19');
    $this->get(route('workspace.overview'))->assertOk()->assertSee('£15 a month.')->assertDontSee('Launch price');
});

test('without a trial the first payment is one of the three', function (): void {
    subscribe($this->workspace, 'starter', ['launchMonths' => 3]);

    expect($this->gateway->calls)->toBe(['launch:2']);
});

test('a discount given later replaces the launch price', function (): void {
    $subscription = subscribe($this->workspace, 'starter', ['launchMonths' => 3]);
    giveAccountDeal($this->user, ['kind' => 'percent', 'percent_off' => 50]);

    expect($subscription->refresh()->launch_ends_at)->toBeNull()
        ->and($subscription->stripe_coupon_id)->toBe('lifna_percent_50');
});

test('customers are emailed once, a week before the launch price ends', function (): void {
    Notification::fake();
    subscribe($this->workspace, 'professional', ['launchMonths' => 3]);
    $this->artisan('lifna:workspace-billing')->assertSuccessful();
    Notification::assertNothingSent();

    $this->travel(86)->days();
    $this->artisan('lifna:workspace-billing')->assertSuccessful();
    $this->artisan('lifna:workspace-billing')->assertSuccessful();

    Notification::assertSentToTimes($this->user, WorkspaceBillingNotification::class, 1);
    Notification::assertSentTo($this->user, WorkspaceBillingNotification::class, fn (WorkspaceBillingNotification $mail): bool => str_contains($mail->lines[0], 'Professional costs £25 a month now, and £35 a month from'));
});

test('free sites do not keep their owner from choosing a plan or paying no management fee', function (): void {
    addServersWithoutLimit($this->user, 2);
    $server = $this->workspace->servers()->firstOrFail();
    $site = Site::factory()->for($this->user)->create(['billing_status' => 'exempt']);
    Environment::factory()->for($site)->create(['type' => 'production', 'server_id' => $server->id]);

    expect(app(WorkspaceBilling::class)->state($this->workspace))->toBe(State::NoPlan)
        ->and(App\Services\Billing\FeeTerms::forWorkspace($this->workspace)->managementPercent)->toBe(0.0);

    $this->actingAs($this->user)->get(route('workspace.usage'))->assertOk()
        ->assertSee('data-choose-plan', false)->assertSee(route('workspace.subscription'));
    $this->actingAs($this->user)->get(route('workspace.subscription'))->assertOk()
        ->assertSee(route('workspace.subscription.checkout', 'professional'));

    Site::factory()->for($this->user)->create(['billing_status' => 'active']);
    expect(app(WorkspaceBilling::class)->state($this->workspace))->toBe(State::NotApplied);
});

test('ending free billing leaves a site on its owner\'s server without a per-site plan', function (): void {
    addServersWithoutLimit($this->user, 1);
    $site = Site::factory()->for($this->user)->create(['billing_status' => 'active', 'hosting' => 'shared']);
    Environment::factory()->for($site)->create(['type' => 'production', 'server_id' => $this->workspace->servers()->firstOrFail()->id]);
    $deal = giveAccountDeal($this->user, ['kind' => 'free']);
    expect($site->fresh()?->billing_status)->toBe('exempt');

    app(BillingDealService::class)->end($deal, null);
    expect($site->fresh()?->billing_status)->toBe('server');
});
