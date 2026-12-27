<?php

declare(strict_types=1);

use App\Enums\TeamRole;
use App\Enums\WorkspaceBillingState as State;
use App\Models\BillingDeal;
use App\Models\Environment;
use App\Models\Server;
use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Billing\PlanCatalogue;
use App\Services\Billing\Workspaces\SubscriptionGateway;
use App\Services\Billing\Workspaces\WorkspaceBilling;
use App\Services\Billing\Workspaces\WorkspaceOverview;
use App\Services\Billing\Workspaces\WorkspaceSubscriptions;
use App\Services\PodEnrolmentService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Spatie\Permission\Models\Role;
use Stripe\Exception\ApiConnectionException;
use Stripe\Exception\InvalidRequestException;
use Tests\Support\FakeSubscriptionGateway;

beforeEach(function (): void {
    config()->set('lifna.plans.billing_enabled', true);
    config()->set('lifna.plans.prices_confirmed', true);
    config()->set('lifna.plans.tax_mode', 'vat_rate');
    config()->set('lifna.pod.enabled', true);
    foreach (['starter', 'professional', 'agency'] as $key) {
        config()->set("lifna.plans.tiers.{$key}.stripe_price_id", "price_{$key}");
    }
    $this->gateway = new FakeSubscriptionGateway;
    app()->instance(SubscriptionGateway::class, $this->gateway);
    $this->owner = User::factory()->create();
    $this->team = Team::create(['name' => 'Studio', 'slug' => 'studio']);
    $this->team->members()->attach($this->owner, ['role' => TeamRole::Owner->value]);
    $this->workspace = Workspace::forTeam($this->team);
});

function teamMember(Team $team, TeamRole $role): User
{
    $user = User::factory()->create();
    $team->members()->attach($user, ['role' => $role->value]);

    return $user;
}

/** Signs in with the team open, as the switcher would leave it. */
function openTeam(User $user, Team $team): void
{
    test()->actingAs($user)->withSession(['current_team_id' => $team->id]);
}

function startPlan(Workspace $workspace, string $plan = 'professional'): void
{
    $workspace->update(['stripe_id' => 'cus_ws']);
    $gateway = app(SubscriptionGateway::class);
    assert($gateway instanceof FakeSubscriptionGateway);
    app(WorkspaceSubscriptions::class)->sync($gateway->put('sub_1', ['priceId' => "price_{$plan}", 'pricePence' => app(PlanCatalogue::class)->find($plan)?->pricePence]));
}

test('every role can look at the plan, and only owners and admins get the buttons', function (TeamRole $role, bool $manages): void {
    startPlan($this->workspace);
    openTeam(teamMember($this->team, $role), $this->team);

    $this->get(route('workspace.overview'))->assertOk()->assertSee('Professional');
    $this->get(route('workspace.subscription'))->assertOk()->assertSee('Professional');
    $this->get(route('workspace.infrastructure'))->assertOk();
    $this->post(route('workspace.subscription.portal'))->assertStatus($manages ? 302 : 403);
    $this->get(route('workspace.subscription.cancel'))->assertStatus($role === TeamRole::Owner ? 200 : 403);
    $this->post(route('workspace.subscription.change.store', 'agency'), ['proration_date' => now()->timestamp]);

    expect($this->workspace->subscription()?->plan_key)->toBe($manages ? 'agency' : 'professional');
})->with([
    'owner' => [TeamRole::Owner, true], 'admin' => [TeamRole::Admin, true],
    'developer' => [TeamRole::Developer, false], 'viewer' => [TeamRole::Viewer, false],
]);

test('the usage estimate counts the subscription in the month it is charged', function (array $state, ?int $launchMonths, string $pence, string $line): void {
    $this->travelTo('2026-12-27 12:00');
    startPlan($this->workspace);
    $dates = array_map(fn (string $value): mixed => str_starts_with($value, '20') ? now()->parse($value) : $value, $state);
    app(WorkspaceSubscriptions::class)->sync($this->gateway->put('sub_1', $dates));
    if ($launchMonths !== null) {
        $this->workspace->subscription()?->update(['launch_ends_at' => ($dates['trialEndsAt'] ?? now())->copy()->addMonths($launchMonths)]);
    }
    Site::factory()->create(['user_id' => $this->owner->id, 'team_id' => $this->team->id, 'billing_status' => 'server', 'hosting' => 'dedicated']);
    openTeam($this->owner, $this->team);

    $html = (string) $this->get(route('workspace.usage'))->assertOk()->getContent();
    $text = (string) preg_replace('/\s+/', ' ', strip_tags($html));

    expect($text)->toContain("{$pence} subscription")
        ->toContain("Estimated total this month {$pence}")
        ->toContain("Includes your Lifna Professional subscription: {$line}");
})->with([
    'trial past the month end' => [['status' => 'trialing', 'trialEndsAt' => '2027-01-09', 'periodEndsAt' => '2027-01-09'], null, '£0.00', '£0.00, free trial until 9 Jan, then £35.00 a month'],
    'trial at the launch price' => [['status' => 'trialing', 'trialEndsAt' => '2027-01-09', 'periodEndsAt' => '2027-01-09'], 3, '£0.00', '£0.00, free trial until 9 Jan, then £25.00 a month at the launch price'],
    'trial ending this month' => [['status' => 'trialing', 'trialEndsAt' => '2026-12-30', 'periodEndsAt' => '2026-12-30'], null, '£35.00', '£35.00, free trial until 30 Dec, then £35.00 a month'],
    'cancelled trial' => [['status' => 'trialing', 'trialEndsAt' => '2026-12-30', 'periodEndsAt' => '2026-12-30', 'cancelsAt' => '2026-12-30'], null, '£0.00', '£0.00, free trial until 30 Dec'],
    'already charged this month' => [['periodEndsAt' => '2027-01-15'], null, '£35.00', '£35.00'],
    'renewing later this month' => [['periodEndsAt' => '2026-12-29'], null, '£35.00', '£35.00'],
    'launch price' => [['periodEndsAt' => '2027-01-27'], 3, '£25.00', '£25.00, the launch price'],
    'cancelled after this month\'s payment' => [['periodEndsAt' => '2027-01-15', 'cancelsAt' => '2027-01-15'], null, '£35.00', '£35.00, ends on 15 Jan'],
    'cancelled before this month\'s renewal' => [['periodEndsAt' => '2026-12-29', 'cancelsAt' => '2026-12-29'], null, '£0.00', '£0.00, ends on 29 Dec'],
]);

test('the usage estimate takes the account discount off the subscription and uses a booked move down', function (): void {
    $this->travelTo('2026-12-27 12:00');
    $deal = new BillingDeal(['kind' => 'percent', 'percent_off' => 50, 'reason' => 'Early customer']);
    $deal->dealable()->associate($this->team)->save();
    startPlan($this->workspace);
    $subscription = $this->workspace->subscription();
    $overview = app(WorkspaceOverview::class);

    expect($overview->subscriptionThisMonth($this->workspace)['pence'] ?? null)->toBe(1750);

    $subscription?->update(['current_period_ends_at' => now()->addDays(2), 'next_plan_key' => 'starter', 'next_plan_at' => now()->addDays(2)]);

    expect($overview->subscriptionThisMonth($this->workspace)['pence'] ?? null)->toBe(750);
});

test('a workspace with no plan has no subscription in its usage estimate', function (): void {
    openTeam($this->owner, $this->team);

    $this->get(route('workspace.usage'))->assertOk()->assertDontSee('data-spend-subscription', false)->assertSee('nothing billed by Lifna');
});

test('someone outside the team never sees or changes its plan', function (): void {
    startPlan($this->workspace);
    openTeam(User::factory()->create(), $this->team);

    $this->get(route('workspace.subscription'))->assertOk()->assertDontSee('Studio');
    $this->post(route('workspace.subscription.cancel.store'));

    expect($this->workspace->subscription()?->cancels_at)->toBeNull();
});

test('nothing changes on screen while workspace billing is off', function (): void {
    config()->set('lifna.plans.billing_enabled', false);
    openTeam($this->owner, $this->team);

    $this->get(route('workspace.overview'))->assertRedirect(route('workspace.usage'));
    $this->get(route('workspace.setup'))->assertRedirect(route('sites.index'));
    $this->post(route('workspace.subscription.checkout', 'starter'), ['terms_accepted' => '1']);
    expect($this->gateway->calls)->toBe([]);
});

test('checkout takes the plan from the catalogue and ignores a price sent by the browser', function (): void {
    openTeam($this->owner, $this->team);
    $this->post(route('workspace.subscription.checkout', 'professional'), ['terms_accepted' => '1', 'price' => 1, 'servers' => 500])->assertRedirect('https://checkout.stripe.com/test');
    $this->post(route('workspace.subscription.checkout', 'made-up'), ['terms_accepted' => '1'])->assertNotFound();

    expect($this->gateway->calls)->toHaveCount(1)->and($this->gateway->calls[0])->toStartWith('checkout:professional');
});

test('a refusal from Stripe is logged with its reason, which only an admin also sees on the page', function (): void {
    config()->set('cashier.secret', 'sk_live_made_up');
    $this->gateway->failure = InvalidRequestException::factory("No such price: 'price_professional' for ada@example.test", 400, null, ['error' => ['param' => 'line_items[0][price]']], null, 'resource_missing', 'line_items[0][price]');
    Log::spy();

    openTeam($this->owner, $this->team);
    $this->post(route('workspace.subscription.checkout', 'professional'), ['terms_accepted' => '1'])->assertRedirect(route('workspace.subscription'))
        ->assertSessionHas('error', fn (string $error): bool => str_contains($error, 'contact support') && ! str_contains($error, 'No such price'));
    Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context): bool => $message === 'Stripe refused a workspace billing request'
        && $context['message'] === "No such price: 'price_professional' for [email]"
        && array_intersect_key($context, ['code' => 1, 'param' => 1, 'keys' => 1, 'doing' => 1]) === [
            'code' => 'resource_missing', 'param' => 'line_items[0][price]', 'keys' => 'live', 'doing' => 'workspace.subscription.checkout',
        ])->once();

    Role::findOrCreate('admin');
    $this->owner->assignRole('admin');
    $this->post(route('workspace.subscription.checkout', 'professional'), ['terms_accepted' => '1'])
        ->assertSessionHas('error', fn (string $error): bool => str_ends_with($error, "Stripe said: No such price: 'price_professional' for [email]"));
});

test('only a passing problem at Stripe asks people to try again', function (): void {
    $this->gateway->failure = ApiConnectionException::factory('Could not connect');
    openTeam($this->owner, $this->team);
    $this->post(route('workspace.subscription.checkout', 'professional'), ['terms_accepted' => '1'])
        ->assertSessionHas('error', 'Stripe could not do that just now, and nothing has changed. Please try again in a minute.');
});

test('setup suggests what the calculator recommended and moves on as each step is done', function (): void {
    openTeam($this->owner, $this->team);
    $this->get(route('workspace.setup', ['servers' => 3, 'provider' => 'manual', 'plan' => '<script>']))->assertOk()->assertSee('Professional');
    expect(session('setup_preferences'))->toBe(['servers' => 3]);

    config()->set('lifna.plans.trial.card_required', false);
    $this->post(route('workspace.subscription.trial'), ['terms_accepted' => '1'])->assertRedirect(route('workspace.setup'));
    expect(app(WorkspaceBilling::class)->state($this->workspace))->toBe(State::Trial);
    $this->get(route('workspace.setup'))->assertOk()->assertSee('Add your first server')->assertDontSee('Connect a server');

    app(PodEnrolmentService::class)->register('one', userId: $this->owner->id, workspaceId: $this->workspace->id);
    $this->get(route('workspace.setup'))->assertRedirect(route('sites.create'));
});

test('choosing a plan needs the terms, and records the agreement', function (): void {
    openTeam($this->owner, $this->team);
    $this->get(route('workspace.setup'))->assertOk()->assertSee('data-agree-terms', false)->assertSee('form="choose-plan"', false);

    foreach ([route('workspace.subscription.checkout', 'starter'), route('workspace.subscription.trial')] as $address) {
        $this->post($address)->assertSessionHasErrors('terms_accepted');
    }
    expect($this->gateway->calls)->toBe([])->and($this->owner->consentRecords()->count())->toBe(0);

    $this->post(route('workspace.subscription.checkout', 'starter'), ['terms_accepted' => '1'])->assertRedirect('https://checkout.stripe.com/test');
    $agreed = $this->owner->consentRecords()->where('type', 'terms')->sole();
    expect($agreed->version)->toBe(config('lifna.legal.terms_version'))->and($agreed->created_at->isToday())->toBeTrue();
});

test('the trial says the plan is free, a card is taken and the server is charged', function (): void {
    config()->set('lifna.plans.trial', ['days' => 14, 'card_required' => true]);
    openTeam($this->owner, $this->team);
    foreach ([route('workspace.setup'), route('workspace.subscription')] as $page) {
        $this->get($page)->assertOk()->assertSee('Try Starter free')->assertSee('data-trial-terms', false)->assertDontSee('No card needed');
    }
    $this->post(route('workspace.subscription.trial'), ['terms_accepted' => '1'])->assertRedirect('https://checkout.stripe.com/test');
    expect($this->gateway->calls)->toBe(['checkout:starter:14:launch3']);
    $this->get(route('pricing'))->assertSee('What does the free trial cover?');
});

test('a full workspace is told why it cannot add a server, and how to', function (): void {
    startPlan($this->workspace, 'starter');
    app(PodEnrolmentService::class)->register('one', userId: $this->owner->id, workspaceId: $this->workspace->id);
    openTeam($this->owner, $this->team);

    $this->get(route('servers.create'))->assertOk()->assertSee('Professional')->assertSee(route('workspace.subscription.change', 'professional'), false);
});

test('a team’s server is managed by its owners and admins, and seen by everyone in it', function (): void {
    startPlan($this->workspace);
    $server = app(PodEnrolmentService::class)->register('one', userId: $this->owner->id, workspaceId: $this->workspace->id);

    expect($server->isOwnedBy(teamMember($this->team, TeamRole::Admin)))->toBeTrue()
        ->and($server->isOwnedBy(teamMember($this->team, TeamRole::Developer)))->toBeFalse()
        ->and($server->isVisibleTo(teamMember($this->team, TeamRole::Viewer)))->toBeTrue()
        ->and($server->isVisibleTo(User::factory()->create()))->toBeFalse();
});

test('a personal server moves to a team only for its holder, and only when the plan has room', function (): void {
    config()->set('lifna.plans.billing_enabled', false);
    $server = app(PodEnrolmentService::class)->register('mine', userId: $this->owner->id);
    $site = Site::factory()->create(['user_id' => $this->owner->id, 'team_id' => $this->team->id, 'server_id' => $server->id, 'billing_status' => 'server']);
    Environment::factory()->create(['site_id' => $site->id, 'server_id' => $server->id]);
    config()->set('lifna.plans.billing_enabled', true);
    startPlan($this->workspace, 'starter');
    $taken = app(PodEnrolmentService::class)->register('taken', userId: $this->owner->id, workspaceId: $this->workspace->id);

    openTeam(teamMember($this->team, TeamRole::Admin), $this->team);
    $this->post(route('servers.team', $server))->assertNotFound();
    openTeam($this->owner, $this->team);
    $this->post(route('servers.team', $server))->assertSessionHas('error');
    expect(Server::findOrFail($server->id)->workspace_id)->not->toBe($this->workspace->id);

    $taken->update(['status' => 'revoked', 'revoked_at' => now()]);
    $this->post(route('servers.team', $server))->assertRedirect(route('servers.index'));
    expect(Server::findOrFail($server->id)->workspace_id)->toBe($this->workspace->id);
});

test('what a server costs elsewhere is a note, never a Lifna charge', function (): void {
    startPlan($this->workspace);
    $server = app(PodEnrolmentService::class)->register('one', userId: $this->owner->id, workspaceId: $this->workspace->id);
    openTeam($this->owner, $this->team);
    $this->patch(route('servers.own-cost', $server), ['own_cost' => '12.50'])->assertRedirect(route('workspace.infrastructure'));

    expect($server->fresh()->own_cost_pence)->toBe(1250);
    $this->get(route('workspace.infrastructure'))->assertSee('12.50');
    $this->artisan('lifna:invoice-servers', ['--month' => now()->format('Y-m'), '--draft' => true]);
    expect(App\Models\ServerInvoice::count())->toBe(0);
    openTeam(teamMember($this->team, TeamRole::Developer), $this->team);
    $this->patch(route('servers.own-cost', $server), ['own_cost' => '1'])->assertNotFound();
});

test('a server with no price recorded is shown as not invoiced, with the update previews it runs', function (): void {
    startPlan($this->workspace);
    $server = app(PodEnrolmentService::class)->register('previews-9', provider: 'hetzner', userId: $this->owner->id, workspaceId: $this->workspace->id);
    $site = Site::factory()->create(['user_id' => $this->owner->id, 'team_id' => $this->team->id]);
    Environment::factory()->count(2)->sequence(['slug' => 'security-1'], ['slug' => 'security-2'])->create(['site_id' => $site->id, 'server_id' => $server->id, 'type' => 'update']);
    openTeam($this->owner, $this->team);

    $this->get(route('workspace.infrastructure'))->assertOk()->assertSee('Not invoiced')->assertDontSee('Not known')->assertSeeText('2 security update previews');
    $this->get(route('workspace.overview'))->assertOk()->assertSee('Servers not invoiced')->assertDontSee('invoiced on the 1st');
    $this->get(route('servers.show', $server))->assertOk()->assertSeeText('2 security update previews');
    $this->get(route('workspace.subscription.cancel'))->assertOk()->assertDontSee('billed through Lifna');

    $server->update(['monthly_price_pence' => 779]);
    $this->get(route('workspace.infrastructure'))->assertSee('£7.79')->assertDontSee('Not invoiced');
    $this->get(route('workspace.overview'))->assertSee('invoiced on the 1st')->assertDontSee('Servers not invoiced');
});

test('every page prompts for a plan until there is one', function (): void {
    openTeam($this->owner, $this->team);
    foreach (['sites.index', 'servers.index', 'workspace.infrastructure', 'account.show', 'support.index'] as $page) {
        $this->get(route($page))->assertOk()->assertSee('data-plan-prompt', false)->assertSee('Studio has no plan yet.');
    }
    foreach (['workspace.setup', 'workspace.subscription', 'workspace.overview'] as $page) {
        $this->get(route($page))->assertOk()->assertDontSee('data-plan-prompt', false);
    }

    openTeam(teamMember($this->team, TeamRole::Developer), $this->team);
    $this->get(route('sites.index'))->assertDontSee('data-plan-prompt', false);

    openTeam($this->owner, $this->team);
    config()->set('lifna.plans.tax_mode');
    $this->get(route('sites.index'))->assertDontSee('data-plan-prompt', false);
    config()->set('lifna.plans.tax_mode', 'none');

    $deal = new BillingDeal(['kind' => 'free', 'reason' => 'Friend']);
    $deal->dealable()->associate($this->team)->save();
    $this->get(route('sites.index'))->assertDontSee('data-plan-prompt', false);
    $deal->delete();

    startPlan($this->workspace);
    $this->get(route('sites.index'))->assertDontSee('data-plan-prompt', false);
    $this->workspace->subscription()?->update(['ended_at' => now()]);
    $this->get(route('sites.index'))->assertSee('Studio’s plan has ended.');
});

test('the admin overview adds up plans, and is prompted for one like any other account', function (): void {
    Role::findOrCreate('admin');
    $this->owner->assignRole('admin');
    startPlan($this->workspace);
    $this->actingAs($this->owner)->get(route('admin.dashboard'))->assertOk()
        ->assertSee('Plans, a month')->assertSee('£35')->assertSee('1 on a plan')->assertDontSee('paying')->assertDontSee('× £25')
        ->assertSee('You have no plan yet.');

    config()->set('lifna.plans.billing_enabled', false);
    $this->get(route('admin.dashboard'))->assertOk()->assertSee('Projected monthly')->assertSee('0 × £25')->assertDontSee('data-plan-prompt', false);
});

test('the simulated payment pages exist only on a demo', function (): void {
    openTeam($this->owner, $this->team);
    $this->get(URL::signedRoute('demo.checkout', [$this->workspace, 'starter']))->assertNotFound();
    $this->get(URL::signedRoute('demo.portal', $this->workspace))->assertNotFound();
});

test('nothing mentions VAT while Lifna is not registered for it', function (): void {
    config()->set('lifna.plans.tax_mode', 'none');
    $this->get(route('pricing'))->assertOk()->assertDontSee('VAT');
    openTeam($this->owner, $this->team);
    $this->get(route('workspace.setup'))->assertOk()->assertDontSee('VAT');
    startPlan($this->workspace, 'starter');
    foreach (['workspace.overview', 'workspace.subscription', 'workspace.infrastructure'] as $page) {
        $this->get(route($page))->assertOk()->assertDontSee('VAT');
    }
    $this->get(route('workspace.subscription.change', 'professional'))->assertOk()->assertDontSee('VAT');
});

test('the launch price is shown with the full price that follows it', function (): void {
    $this->get(route('pricing'))->assertOk()
        ->assertSeeInOrder(['£10', 'then £15 a month', '£25', 'then £35 a month', '£50', 'then £75 a month'])
        ->assertSee('The launch price is for new customers')
        ->assertDontSee('was £');
    openTeam($this->owner, $this->team);
    $this->get(route('workspace.setup'))->assertOk()->assertSee('For your first 3 months, then')->assertSee('£15 a month');

    config()->set('lifna.plans.launch.months', 0);
    $this->get(route('pricing'))->assertOk()->assertDontSee('data-launch-price', false);
    $this->get(route('workspace.setup'))->assertOk()->assertDontSee('data-launch-price', false);
});

test('moving up during the launch price says when the full price starts', function (): void {
    $this->travelTo('2027-01-04 10:00');
    $this->workspace->update(['stripe_id' => 'cus_ws']);
    app(WorkspaceSubscriptions::class)->sync(app(SubscriptionGateway::class)->put('sub_1', ['priceId' => 'price_starter', 'pricePence' => 1500, 'launchMonths' => 3, 'periodEndsAt' => now()->addMonth()]));
    openTeam($this->owner, $this->team);

    $this->get(route('workspace.subscription.change', 'professional'))->assertOk()->assertSee('£25.00')->assertSee('then £35.00 from 4 Apr 2027');
});

test('while checkout is closed the plan pages say so, and mention no card or trial', function (string $key): void {
    foreach (str_contains($key, '*') ? ['starter', 'professional', 'agency'] : [''] as $tier) {
        config()->set(str_replace('*', $tier, $key));
    }
    config()->set('lifna.plans.trial.card_required', true);
    openTeam($this->owner, $this->team);

    foreach ([route('workspace.setup'), route('workspace.subscription')] as $page) {
        $this->get($page)->assertOk()->assertSee('data-plans-closed', false)->assertSee('Plans aren’t open yet')
            ->assertSee('data-plan="professional"', false)
            ->assertDontSee('data-trial-terms', false)->assertDontSee('We take a card')->assertDontSee('Try Professional free')->assertDontSee('/checkout', false);
    }
})->with(['no tax mode' => 'lifna.plans.tax_mode', 'no Stripe prices' => 'lifna.plans.tiers.*.stripe_price_id']);

test('setup offers only plans that cover the servers someone already has', function (): void {
    // Handed over before plans were switched on, when no server was refused.
    config()->set('lifna.plans.billing_enabled', false);
    foreach (['one', 'two'] as $name) {
        Server::factory()->create(['name' => $name, 'user_id' => $this->owner->id, 'workspace_id' => $this->workspace->id]);
    }
    config()->set('lifna.plans.billing_enabled', true);
    config()->set('lifna.plans.trial.card_required', true);
    openTeam($this->owner, $this->team);

    $this->get(route('workspace.setup'))->assertOk()->assertDontSee('data-plans-closed', false)
        ->assertSee('Remove 1 to use this plan')->assertDontSee('Try Starter free')->assertSee('Try Professional free');
});
