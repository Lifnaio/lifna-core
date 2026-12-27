<?php

use App\Models\Site;
use App\Models\User;
use App\Services\TeamService;
use App\Services\WorkspaceSpendService;
use Stripe\Exception\InvalidRequestException;
use Stripe\StripeClient;

function fakeWorkspaceStripe(array $invoices = []): ArrayObject
{
    $calls = new ArrayObject;
    $stripe = Mockery::mock(StripeClient::class);
    $stripe->invoices = new class($invoices, $calls)
    {
        public function __construct(private readonly array $invoices, private ArrayObject $calls) {}

        public function all(array $params): stdClass
        {
            $this->calls[] = ['invoices.all', $params];

            return (object) ['data' => array_map(fn (array $invoice): stdClass => (object) $invoice, $this->invoices)];
        }
    };
    $stripe->customers = new class($calls)
    {
        public function __construct(private ArrayObject $calls) {}

        public function create(array $params): stdClass
        {
            $this->calls[] = ['customers.create', $params];

            return (object) ['id' => 'cus_new'];
        }
    };
    $stripe->billingPortal = (object) ['sessions' => new class($calls)
    {
        public function __construct(private ArrayObject $calls) {}

        public function create(array $params): stdClass
        {
            $this->calls[] = ['portal.create', $params];

            return (object) ['url' => 'https://billing.stripe.com/p/session/test_123'];
        }
    }];
    app()->instance(StripeClient::class, $stripe);

    return $calls;
}

test('the header and account menu link to members, usage and billing, integrations and help', function (): void {
    $user = User::factory()->create();

    $html = (string) $this->actingAs($user)->get(route('workspace.usage'))->assertOk()->getContent();

    expect($html)
        ->toContain('data-workspace-nav')
        ->toContain('href="' . route('workspace.members') . '"')
        ->toContain('href="' . route('workspace.usage') . '"')
        ->toContain('href="' . route('workspace.billing') . '"')
        ->toContain('href="' . route('account.show', ['tab' => 'connected']) . '"')
        ->toContain('<span data-sidebar-label class="min-w-0 flex-1 truncate">Usage and billing</span>')
        ->toContain('Help and support');
    expect(preg_match_all('/href="' . preg_quote(route('workspace.usage'), '/') . '"\s+data-nav-item\s+aria-current="page"/', $html))->toBe(1);
});

test('members in the personal space offers to create a team', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('workspace.members'))
        ->assertOk()
        ->assertSee('Invite people with a team')
        ->assertSee(route('teams.create'), false);
});

test('members in a team goes to that team', function (): void {
    $user = User::factory()->create();
    $team = app(TeamService::class)->create($user, 'Acme');

    $this->actingAs($user)->withSession(['current_team_id' => $team->id])
        ->get(route('workspace.members'))
        ->assertRedirect(route('teams.show', $team));
});

test('usage and spend covers the selected team sites and adds up their monthly cost', function (): void {
    $user = User::factory()->create();
    $team = app(TeamService::class)->create($user, 'Acme');
    Site::factory()->for($user)->create(['name' => 'Personal blog', 'slug' => 'personal-blog']);
    Site::factory()->for($user)->create([
        'team_id' => $team->id,
        'name' => 'Acme shop',
        'slug' => 'acme-shop',
        'billing_status' => 'active',
        'storage_addon_blocks' => 1,
        'meilisearch_enabled' => true,
    ]);

    $this->actingAs($user)->withSession(['current_team_id' => $team->id])
        ->get(route('workspace.usage'))
        ->assertOk()
        ->assertSee('Acme shop')
        ->assertDontSee('Personal blog')
        ->assertSee('£40.00');
});

test('usage adds the monthly price of dedicated servers that run the workspace sites', function (): void {
    $user = User::factory()->create();
    $server = App\Models\Server::factory()->create(['name' => 'fernhill-01', 'slug' => 'fernhill-01', 'pool' => 'dedicated', 'user_id' => $user->id, 'monthly_price_pence' => 5900]);
    App\Models\Server::factory()->create(['name' => 'idle-02', 'slug' => 'idle-02', 'pool' => 'dedicated', 'user_id' => $user->id, 'monthly_price_pence' => 9900]);
    Site::factory()->for($user)->create(['name' => 'Fernhill Dental', 'slug' => 'fernhill-dental', 'billing_status' => 'server', 'hosting' => 'dedicated', 'server_id' => $server->id]);

    $this->actingAs($user)
        ->get(route('workspace.usage'))
        ->assertOk()
        ->assertSee('data-spend-server="fernhill-01"', false)
        ->assertSee('fernhill-01, server billed by Lifna')
        ->assertSeeInOrder(['data-site-servers', 'fernhill-01'], false)
        ->assertDontSee('On your server')
        ->assertSee('£59.00')
        ->assertDontSee('idle-02');
});

test('each site shows its share of the servers it uses, counted from the day a server is billed, and the shares add up', function (): void {
    config(['lifna.exchange_rates_url' => '', 'lifna.server_billing.management_percent' => 0, 'lifna.server_billing.management_minimum_pence' => 0]);
    $this->travelTo('2026-03-26 12:00:00');
    $user = User::factory()->create();
    $server = fn (string $name): App\Models\Server => App\Models\Server::factory()->create([
        'name' => $name, 'slug' => $name, 'user_id' => $user->id, 'provider' => 'hetzner', 'provider_server_id' => $name,
        'monthly_cost_minor' => 1000, 'cost_currency' => 'GBP', 'monthly_price_pence' => 1000,
    ]);
    [$live, $previews] = [$server('live-1'), $server('previews-1')];
    $sites = collect(['alpha', 'beta', 'gamma'])->map(fn (string $slug): Site => Site::factory()->for($user)->create(['name' => $slug, 'slug' => $slug, 'billing_status' => 'server']));
    $sites->each(fn (Site $site) => App\Models\Environment::factory()->for($site)->create(['server_id' => $live->id]));
    App\Models\Environment::factory()->for($sites[0])->create(['slug' => 'staging', 'type' => 'staging', 'server_id' => $previews->id]);

    $costs = app(WorkspaceSpendService::class)->serverCosts(App\Models\Server::orderBy('name')->get(), $user->sites()->orderBy('name')->get());

    // Six of March's 31 days: £10 becomes £1.94 for each server.
    expect($costs[0])->pence->toBe(194)->full_month_pence->toBe(1000)->billed_from->toBe('2026-03-26')
        ->and(array_values($costs[0]['shares']))->toBe([64, 65, 65])
        ->and($costs[1]['shares'])->toBe([$sites[0]->id => 194]);

    $this->actingAs($user)->get(route('workspace.usage'))->assertOk()
        ->assertSeeInOrder(['live-1', 'Also on previews-1', '£2.58', 'Server share', '£0.65', '£0.65', 'Estimated total this month', '£3.88'])
        ->assertSeeText('£1.94 from 26 Mar, then £10.00 a month')
        ->assertDontSee('No site charge');

    $this->travelTo('2026-04-10 12:00:00');
    $this->get(route('workspace.usage'))->assertSee('£20.00')->assertDontSee('a month</li>', false)->assertDontSee('from 26 Mar');
});

test('a site whose storage could not be measured says so instead of 0 MB', function (): void {
    $site = Site::factory()->for(User::factory())->create();
    $record = App\Models\UsageRecord::create(['site_id' => $site->id, 'period' => now()->format('Y-m'), 'db_size_bytes' => 0, 'files_size_bytes' => 0, 'visits' => 0, 'bandwidth_bytes' => 0, 'recorded_at' => now()]);
    expect(app(WorkspaceSpendService::class)->siteRow($site->fresh())['storage_mb'])->toBeNull();

    $record->update(['files_size_bytes' => 3 * 1024 * 1024]);
    expect(app(WorkspaceSpendService::class)->siteRow($site->fresh())['storage_mb'])->toBe(3.0);
});

test('usage and billing share one header with tabs and the Stripe portal button', function (): void {
    config()->set('cashier.secret', 'sk_test_123');
    fakeWorkspaceStripe();
    $user = User::factory()->create();

    foreach (['workspace.usage', 'workspace.billing'] as $route) {
        $this->actingAs($user)->get(route($route))
            ->assertOk()
            ->assertSee('Usage and billing')
            ->assertSee('This month')
            ->assertSee('Invoices and payment')
            ->assertSee('Manage billing in Stripe')
            ->assertSee(route('workspace.billing.portal'), false);
    }
});

test('spend rows price live, trial and exempt sites differently', function (): void {
    $user = User::factory()->create();
    $spend = app(WorkspaceSpendService::class);

    $live = $spend->siteRow(Site::factory()->for($user)->create(['billing_status' => 'active', 'visitor_addon_blocks' => 2]));
    $trial = $spend->siteRow(Site::factory()->for($user)->create(['billing_status' => 'free', 'trial_ends_at' => now()->addDays(5)]));
    $exempt = $spend->siteRow(Site::factory()->for($user)->create(['billing_status' => 'exempt', 'storage_addon_blocks' => 3]));
    $pastDue = $spend->siteRow(Site::factory()->for($user)->create(['billing_status' => 'past_due']));

    expect($live['plan_label'])->toBe('Live, per site')
        ->and($live['total_pence'])->toBe(2500 + 2 * 500)
        ->and($trial['plan_label'])->toBe('Per-site trial')
        ->and($trial['total_pence'])->toBe(0)
        ->and($exempt['plan_label'])->toBe('No site charge')
        ->and($exempt['total_pence'])->toBe(0)
        ->and($pastDue['plan_label'])->toBe('Payment due')
        ->and($pastDue['total_pence'])->toBe(2500);
});

test('billing shows the card on file and every site the person owns, in any team', function (): void {
    $user = User::factory()->create(['pm_type' => 'visa', 'pm_last_four' => '4242']);
    $team = app(TeamService::class)->create($user, 'Acme');
    Site::factory()->for($user)->create(['team_id' => $team->id, 'name' => 'Acme shop', 'billing_status' => 'active']);
    Site::factory()->for($user)->create(['name' => 'Personal blog']);

    $this->actingAs($user)->get(route('workspace.billing'))
        ->assertOk()
        ->assertSee('Visa ending 4242')
        ->assertSee('Manage payment method')
        ->assertSee('Acme shop')
        ->assertSee('Personal blog')
        ->assertSee('No invoices yet');
});

test('billing asks for a card when there is none', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)->get(route('workspace.billing'))
        ->assertOk()
        ->assertSee('No card on file')
        ->assertSee('Add payment method');
});

test('billing picks up a card added or removed in the Stripe portal', function (): void {
    $user = User::factory()->create(['stripe_id' => 'cus_123']);
    fakeWorkspaceStripe();
    $customers = new class
    {
        public ?stdClass $card = null;

        public function retrieve(string $id, array $params): stdClass
        {
            return (object) ['id' => $id, 'invoice_settings' => (object) ['default_payment_method' => $this->card]];
        }
    };
    $customers->card = (object) ['id' => 'pm_1', 'type' => 'card', 'card' => (object) ['brand' => 'mastercard', 'last4' => '4444']];
    app(StripeClient::class)->customers = $customers;

    $this->actingAs($user)->get(route('workspace.billing'))->assertOk()->assertSee('Mastercard ending 4444')->assertDontSee('No card on file');
    expect($user->fresh()->hasDefaultPaymentMethod())->toBeTrue();

    $customers->card = null;
    $this->actingAs($user)->get(route('workspace.billing'))->assertOk()->assertSee('No card on file');
});

test('billing keeps the card it knows when Stripe cannot be read', function (): void {
    $user = User::factory()->create(['stripe_id' => 'cus_123', 'pm_type' => 'visa', 'pm_last_four' => '4242']);
    fakeWorkspaceStripe();

    $this->actingAs($user)->get(route('workspace.billing'))->assertOk()->assertSee('Visa ending 4242');
});

test('billing lists Stripe invoices', function (): void {
    $user = User::factory()->create(['stripe_id' => 'cus_123']);
    $calls = fakeWorkspaceStripe([[
        'id' => 'in_1',
        'number' => 'LIFNA-0001',
        'created' => now()->setDate(2026, 12, 1)->timestamp,
        'total' => 3000,
        'currency' => 'gbp',
        'status' => 'paid',
        'hosted_invoice_url' => 'https://invoice.stripe.com/i/test',
    ]]);

    $this->actingAs($user)->get(route('workspace.billing'))
        ->assertOk()
        ->assertSee('LIFNA-0001')
        ->assertSee('1 Dec 2026')
        ->assertSee('£30.00')
        ->assertSee('Paid')
        ->assertSee('https://invoice.stripe.com/i/test', false);

    expect($calls[0])->toBe(['invoices.all', ['customer' => 'cus_123', 'limit' => 12]]);
});

test('billing says so when Stripe invoices cannot be loaded', function (): void {
    $user = User::factory()->create(['stripe_id' => 'cus_123']);
    $stripe = Mockery::mock(StripeClient::class);
    $stripe->invoices = new class
    {
        public function all(array $params): never
        {
            throw new RuntimeException('Stripe is down');
        }
    };
    app()->instance(StripeClient::class, $stripe);

    $this->actingAs($user)->get(route('workspace.billing'))
        ->assertOk()
        ->assertSee('We could not load your invoices from Stripe just now.');
});

test('the billing portal creates a Stripe customer when needed and returns to billing', function (): void {
    $user = User::factory()->create();
    $calls = fakeWorkspaceStripe();

    $this->actingAs($user)->post(route('workspace.billing.portal'))
        ->assertRedirect('https://billing.stripe.com/p/session/test_123');

    expect($user->fresh()->stripe_id)->toBe('cus_new')
        ->and($calls[1])->toBe(['portal.create', ['customer' => 'cus_new', 'return_url' => route('workspace.billing')]]);
});

test('the billing portal is unavailable without Stripe keys', function (): void {
    config(['cashier.secret' => null]);

    $this->actingAs(User::factory()->create())->post(route('workspace.billing.portal'))->assertNotFound();
});

test('workspace pages need a signed-in person', function (): void {
    $this->get(route('workspace.usage'))->assertRedirect(route('login'));
    $this->get(route('workspace.billing'))->assertRedirect(route('login'));
});

test('billing shows an active Live plan subscription', function (): void {
    $user = User::factory()->create(['pm_type' => 'visa', 'pm_last_four' => '4242']);
    Site::factory()->for($user)->create(['billing_status' => 'active']);
    $user->subscriptions()->create([
        'type' => 'default',
        'stripe_id' => 'sub_123',
        'stripe_status' => 'active',
        'stripe_price' => 'price_live',
        'quantity' => 1,
    ]);

    $this->actingAs($user)->get(route('workspace.billing'))
        ->assertOk()
        ->assertSee('Subscribed')
        ->assertSee('1 × £25.00');
});

test('the billing page lets its portal form redirect to Stripe', function (): void {
    fakeWorkspaceStripe();

    $csp = $this->actingAs(User::factory()->create())->get(route('workspace.billing'))
        ->assertOk()
        ->headers->get('Content-Security-Policy');

    expect($csp)->toContain("form-action 'self' https://billing.stripe.com");
});

test('other pages keep form-action to Lifna only', function (): void {
    $csp = $this->actingAs(User::factory()->create())->get(route('workspace.members'))
        ->headers->get('Content-Security-Policy');

    expect($csp)->toContain("form-action 'self'")->not->toContain('billing.stripe.com');
});

test('the billing portal replaces a Stripe customer these keys do not know', function (): void {
    $user = User::factory()->create(['stripe_id' => 'cus_from_test_mode']);
    $calls = new ArrayObject;
    $stripe = Mockery::mock(StripeClient::class);
    $stripe->customers = new class($calls)
    {
        public function __construct(private ArrayObject $calls) {}

        public function create(array $params): stdClass
        {
            $this->calls[] = ['customers.create', $params];

            return (object) ['id' => 'cus_live'];
        }
    };
    $stripe->billingPortal = (object) ['sessions' => new class($calls)
    {
        public function __construct(private ArrayObject $calls) {}

        public function create(array $params): stdClass
        {
            $this->calls[] = ['portal.create', $params];
            if ($params['customer'] === 'cus_from_test_mode') {
                throw InvalidRequestException::factory("No such customer: 'cus_from_test_mode'", 400, null, null, null, 'resource_missing', 'customer');
            }

            return (object) ['url' => 'https://billing.stripe.com/p/session/live_123'];
        }
    }];
    app()->instance(StripeClient::class, $stripe);

    $this->actingAs($user)->post(route('workspace.billing.portal'))
        ->assertRedirect('https://billing.stripe.com/p/session/live_123');

    expect($user->fresh()->stripe_id)->toBe('cus_live')
        ->and(array_column($calls->getArrayCopy(), 0))->toBe(['portal.create', 'customers.create', 'portal.create']);
});

test('the billing portal tells the person when Stripe refuses', function (string $stripeMessage, string $shown): void {
    $user = User::factory()->create(['stripe_id' => 'cus_123']);
    $stripe = Mockery::mock(StripeClient::class);
    $stripe->billingPortal = (object) ['sessions' => new readonly class($stripeMessage)
    {
        public function __construct(private string $message) {}

        public function create(array $params): never
        {
            throw InvalidRequestException::factory($this->message, 400);
        }
    }];
    app()->instance(StripeClient::class, $stripe);

    $this->actingAs($user)->from(route('workspace.billing'))->post(route('workspace.billing.portal'))
        ->assertRedirect(route('workspace.billing'))
        ->assertSessionHas('error', $shown);
})->with([
    'portal not activated' => [
        'No configuration provided and your live mode default configuration has not been created. Provide a configuration or create your default by saving your customer portal settings in live mode at https://dashboard.stripe.com/settings/billing/portal.',
        'Card payments are not fully set up yet: the Stripe customer portal has not been activated. Please contact support.',
    ],
    'anything else' => [
        'Invalid email address.',
        'Stripe could not open the billing portal: Invalid email address.',
    ],
]);

test('usage shows how many trial days a site has left', function (): void {
    $user = User::factory()->create();
    Site::factory()->for($user)->create(['name' => 'Trial site', 'slug' => 'trial-site', 'trial_ends_at' => now()->addDays(41)->subHour()]);

    $this->actingAs($user)->get(route('workspace.usage'))
        ->assertOk()
        ->assertSee('Per-site trial, 41 days left');
});
