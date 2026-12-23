<?php

use App\Models\Agency;
use App\Models\BillingDeal;
use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use App\Services\BillingDealResolver;
use App\Services\BillingDealService;
use App\Services\LivePlanSubscriptionService;
use Spatie\Permission\Models\Role;
use Stripe\Exception\InvalidRequestException;
use Stripe\StripeClient;

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    config(['lifna.base_price_pence' => 2500]);
});

function dealAdmin(): User
{
    $admin = User::factory()->create(['account_type' => 'admin', 'name' => 'Ada Admin']);
    $admin->assignRole('admin');

    return $admin;
}

function giveDeal(User|Team|Site $target, array $terms, ?User $admin = null): BillingDeal
{
    return app(BillingDealService::class)->give($target, $terms + ['reason' => 'Test deal'], $admin ?? dealAdmin());
}

function fakeCouponStripe(array $existingCoupons = []): ArrayObject
{
    $calls = new ArrayObject;
    $stripe = Mockery::mock(StripeClient::class);
    $stripe->coupons = new class($calls, $existingCoupons)
    {
        public function __construct(private ArrayObject $calls, private readonly array $existing) {}

        public function retrieve(string $id): stdClass
        {
            $this->calls[] = ['coupons.retrieve', $id];
            if (! in_array($id, $this->existing, true)) {
                throw InvalidRequestException::factory('No such coupon', 404, null, null, null, 'resource_missing');
            }

            return (object) ['id' => $id];
        }

        public function create(array $params): stdClass
        {
            $this->calls[] = ['coupons.create', $params];

            return (object) ['id' => $params['id']];
        }
    };
    $stripe->subscriptions = new class($calls)
    {
        public function __construct(private ArrayObject $calls) {}

        public function update(string $id, array $params): stdClass
        {
            $this->calls[] = ['subscriptions.update', $id, $params];

            return (object) ['id' => $id];
        }
    };
    app()->instance(StripeClient::class, $stripe);

    return $calls;
}

function subscribedOwner(): User
{
    $user = User::factory()->create(['stripe_id' => 'cus_deal']);
    $user->subscriptions()->create([
        'type' => 'default',
        'stripe_id' => 'sub_deal',
        'stripe_status' => 'active',
        'stripe_price' => 'price_live',
        'quantity' => 1,
    ]);

    return $user;
}

test('a deal takes the right amount off a site price and never more than the price', function (): void {
    expect((new BillingDeal(['kind' => 'percent', 'percent_off' => 20]))->discountPence(2500))->toBe(500)
        ->and((new BillingDeal(['kind' => 'percent', 'percent_off' => 12.5]))->discountPence(2500))->toBe(313)
        ->and((new BillingDeal(['kind' => 'fixed', 'amount_off_pence' => 1000]))->discountPence(2500))->toBe(1000)
        ->and((new BillingDeal(['kind' => 'fixed', 'amount_off_pence' => 9000]))->discountPence(2500))->toBe(2500)
        ->and((new BillingDeal(['kind' => 'free']))->discountPence(2500))->toBe(2500);
});

test('deal labels read plainly', function (): void {
    expect((new BillingDeal(['kind' => 'free']))->label())->toBe('Free plan')
        ->and((new BillingDeal(['kind' => 'percent', 'percent_off' => 20]))->label())->toBe('20% off')
        ->and((new BillingDeal(['kind' => 'percent', 'percent_off' => 12.5]))->label())->toBe('12.5% off')
        ->and((new BillingDeal(['kind' => 'fixed', 'amount_off_pence' => 500]))->label())->toBe('£5.00 off per site each month');
});

test('the most specific deal wins: site, then team, then customer', function (): void {
    $owner = User::factory()->create();
    $team = Team::factory()->create();
    $teamSite = Site::factory()->for($owner)->create(['team_id' => $team->id]);
    $carvedOut = Site::factory()->for($owner)->create(['team_id' => $team->id]);
    $personal = Site::factory()->for($owner)->create();

    giveDeal($owner, ['kind' => 'percent', 'percent_off' => 10]);
    giveDeal($team, ['kind' => 'percent', 'percent_off' => 30]);
    giveDeal($carvedOut, ['kind' => 'fixed', 'amount_off_pence' => 200]);

    $resolver = app(BillingDealResolver::class);

    expect($resolver->effectiveFor($personal)->label())->toBe('10% off')
        ->and($resolver->effectiveFor($teamSite)->label())->toBe('30% off')
        ->and($resolver->effectiveFor($carvedOut)->label())->toBe('£2.00 off per site each month');
});

test('an approved agency volume discount applies when nothing more specific does', function (): void {
    $agency = Agency::factory()->create(['discount_status' => 'approved', 'discount_percent' => 10]);
    $site = Site::factory()->create(['agency_id' => $agency->id]);

    $deal = app(BillingDealResolver::class)->effectiveFor($site);

    expect($deal->label())->toBe('10% off')
        ->and($deal->exists)->toBeFalse();

    giveDeal($site, ['kind' => 'free']);

    expect(app(BillingDealResolver::class)->effectiveFor($site->fresh())->isFree())->toBeTrue();
});

test('a free plan for a customer makes all their sites free, including new ones', function (): void {
    $owner = User::factory()->create();
    $active = Site::factory()->for($owner)->create(['billing_status' => 'active', 'billing_started_at' => now()]);
    $blocked = Site::factory()->for($owner)->create(['billing_status' => 'free', 'status' => 'billing_required', 'trial_ends_at' => now()->subDay()]);
    $someoneElse = Site::factory()->create(['billing_status' => 'active']);

    giveDeal($owner, ['kind' => 'free']);

    expect($active->fresh()->billing_status)->toBe('exempt')
        ->and($blocked->fresh()->billing_status)->toBe('exempt')
        ->and($blocked->fresh()->status)->toBe('active')
        ->and($someoneElse->fresh()->billing_status)->toBe('active');

    $new = Site::factory()->for($owner)->create(['billing_status' => 'free']);
    app(BillingDealService::class)->apply([$new]);

    expect($new->fresh()->billing_status)->toBe('exempt');
});

test('a free plan for a team covers only that team\'s sites', function (): void {
    $owner = User::factory()->create();
    $team = Team::factory()->create();
    $inTeam = Site::factory()->for($owner)->create(['team_id' => $team->id, 'billing_status' => 'active']);
    $personal = Site::factory()->for($owner)->create(['billing_status' => 'active']);

    giveDeal($team, ['kind' => 'free']);

    expect($inTeam->fresh()->billing_status)->toBe('exempt')
        ->and($personal->fresh()->billing_status)->toBe('active');
});

test('ending a free plan puts the sites back on standard billing', function (): void {
    $owner = User::factory()->create();
    $site = Site::factory()->for($owner)->create(['billing_status' => 'active', 'custom_domain' => 'www.example.com']);
    $admin = dealAdmin();

    $deal = giveDeal($owner, ['kind' => 'free'], $admin);
    app(BillingDealService::class)->end($deal, $admin);

    expect($site->fresh()->billing_status)->toBe('free')
        ->and($site->fresh()->status)->toBe('billing_required')
        ->and($deal->fresh()->ended_at)->not->toBeNull()
        ->and($deal->fresh()->ended_by_id)->toBe($admin->id);
});

test('a new deal replaces the old one and keeps it in the history', function (): void {
    $owner = User::factory()->create();
    $admin = dealAdmin();

    $first = giveDeal($owner, ['kind' => 'percent', 'percent_off' => 10], $admin);
    $second = giveDeal($owner, ['kind' => 'percent', 'percent_off' => 25], $admin);

    expect($first->fresh()->ended_at)->not->toBeNull()
        ->and($first->fresh()->ended_by_id)->toBe($admin->id)
        ->and(app(BillingDealService::class)->activeDealOn($owner)->is($second))->toBeTrue()
        ->and(BillingDeal::count())->toBe(2);
});

test('deals past their end date expire and their sites go back to standard billing', function (): void {
    $owner = User::factory()->create();
    $site = Site::factory()->for($owner)->create(['billing_status' => 'active']);
    $deal = giveDeal($owner, ['kind' => 'free', 'ends_at' => now()->addMonth()]);

    expect($site->fresh()->billing_status)->toBe('exempt');

    $this->travel(32)->days();
    $this->artisan('lifna:expire-billing-deals')->expectsOutputToContain('Ended 1 billing deal(s).')->assertSuccessful();

    expect($deal->fresh()->ended_at)->not->toBeNull()
        ->and($deal->fresh()->ended_by_id)->toBeNull()
        ->and($site->fresh()->billing_status)->toBe('free');
});

test('the Live plan discount adds up each paid site\'s deal and skips free ones', function (): void {
    $owner = User::factory()->create();
    $team = Team::factory()->create();
    Site::factory()->for($owner)->create(['billing_status' => 'active']);
    Site::factory()->for($owner)->create(['billing_status' => 'active', 'team_id' => $team->id]);
    $trial = Site::factory()->for($owner)->create(['billing_status' => 'free']);

    giveDeal($owner, ['kind' => 'percent', 'percent_off' => 20]);
    giveDeal($team, ['kind' => 'fixed', 'amount_off_pence' => 1000]);
    giveDeal($trial, ['kind' => 'free']);

    expect(app(LivePlanSubscriptionService::class)->monthlyDiscountPence($owner))->toBe(500 + 1000);
});

test('the discount goes onto the Stripe subscription as one amount-off coupon', function (): void {
    $calls = fakeCouponStripe();
    $owner = subscribedOwner();
    Site::factory()->for($owner)->count(2)->create(['billing_status' => 'active']);
    giveDeal($owner, ['kind' => 'percent', 'percent_off' => 20]);

    app(LivePlanSubscriptionService::class)->syncDiscount($owner->fresh());

    expect($calls->getArrayCopy())->toContain(['coupons.create', [
        'id' => 'lifna_discount_1000_gbp',
        'name' => 'Lifna discount',
        'amount_off' => 1000,
        'currency' => 'gbp',
        'duration' => 'forever',
    ]])->toContain(['subscriptions.update', 'sub_deal', ['discounts' => [['coupon' => 'lifna_discount_1000_gbp']]]])
        ->and($owner->fresh()->live_plan_coupon_id)->toBe('lifna_discount_1000_gbp');
});

test('the coupon sync reuses an existing coupon and does nothing when the amount is unchanged', function (): void {
    $calls = fakeCouponStripe(['lifna_discount_500_gbp']);
    $owner = subscribedOwner();
    Site::factory()->for($owner)->create(['billing_status' => 'active']);
    giveDeal($owner, ['kind' => 'percent', 'percent_off' => 20]);

    $livePlan = app(LivePlanSubscriptionService::class);
    $livePlan->syncDiscount($owner->fresh());
    $livePlan->syncDiscount($owner->fresh());

    $kinds = array_map(fn (array $call): string => $call[0], $calls->getArrayCopy());
    expect($kinds)->not->toContain('coupons.create')
        ->and(array_count_values($kinds)['subscriptions.update'])->toBe(1);
});

test('the coupon comes off the subscription when the discount ends', function (): void {
    $calls = fakeCouponStripe();
    $owner = subscribedOwner();
    $owner->forceFill(['live_plan_coupon_id' => 'lifna_discount_500_gbp'])->save();
    Site::factory()->for($owner)->create(['billing_status' => 'active']);

    app(LivePlanSubscriptionService::class)->syncDiscount($owner->fresh());

    expect($calls->getArrayCopy())->toContain(['subscriptions.update', 'sub_deal', ['discounts' => '']])
        ->and($owner->fresh()->live_plan_coupon_id)->toBeNull();
});

test('admins see the billing deals page', function (): void {
    $admin = dealAdmin();
    $owner = User::factory()->create(['email' => 'charity@example.com']);
    giveDeal($owner, ['kind' => 'percent', 'percent_off' => 50, 'reason' => 'Registered charity'], $admin);

    $this->actingAs($admin)->get(route('admin.billing-deals'))
        ->assertOk()
        ->assertSee('Give a deal')
        ->assertSee('charity@example.com')
        ->assertSee('50% off')
        ->assertSee('Registered charity')
        ->assertSee('Ada Admin');
});

test('customers cannot open the billing deals page', function (): void {
    $this->actingAs(User::factory()->create(['account_type' => 'customer']))
        ->get(route('admin.billing-deals'))
        ->assertForbidden();
});

test('an admin can give a team a discount for a number of months', function (): void {
    $admin = dealAdmin();
    $team = Team::factory()->create(['slug' => 'acme']);

    $this->actingAs($admin)->post(route('admin.billing-deals.store'), [
        'target_type' => 'team',
        'target' => 'acme',
        'kind' => 'fixed',
        'amount_off' => '7.50',
        'duration' => 'months',
        'months' => 3,
        'reason' => 'Launch partner',
    ])->assertRedirect(route('admin.billing-deals'))->assertSessionHas('success');

    $deal = BillingDeal::sole();
    expect($deal->dealable->is($team))->toBeTrue()
        ->and($deal->amount_off_pence)->toBe(750)
        ->and($deal->percent_off)->toBeNull()
        ->and($deal->ends_at->isSameDay(now()->addMonths(3)))->toBeTrue()
        ->and($deal->created_by_id)->toBe($admin->id);
});

test('giving a deal checks the target exists and the amount makes sense', function (): void {
    $this->actingAs(dealAdmin())->post(route('admin.billing-deals.store'), [
        'target_type' => 'customer',
        'target' => 'nobody@example.com',
        'kind' => 'percent',
        'percent_off' => 150,
        'duration' => 'forever',
        'reason' => 'Oops',
    ])->assertSessionHasErrors(['percent_off']);

    $this->actingAs(dealAdmin())->post(route('admin.billing-deals.store'), [
        'target_type' => 'customer',
        'target' => 'nobody@example.com',
        'kind' => 'free',
        'duration' => 'forever',
        'reason' => 'Oops',
    ])->assertSessionHasErrors(['target']);

    expect(BillingDeal::count())->toBe(0);
});

test('an admin can end a deal early', function (): void {
    $admin = dealAdmin();
    $site = Site::factory()->create(['billing_status' => 'active']);
    $deal = giveDeal($site, ['kind' => 'free'], $admin);

    $this->actingAs($admin)->post(route('admin.billing-deals.end', $deal))->assertSessionHas('success');

    expect($deal->fresh()->ended_by_id)->toBe($admin->id)
        ->and($site->fresh()->billing_status)->toBe('free');
});

test('the sites list will not charge a site that is free through its team', function (): void {
    $admin = dealAdmin();
    $team = Team::factory()->create();
    $site = Site::factory()->create(['team_id' => $team->id, 'billing_status' => 'active']);
    giveDeal($team, ['kind' => 'free'], $admin);

    $this->actingAs($admin)
        ->patch(route('admin.sites.billing-exemption', $site), ['billing_exempt' => '0'])
        ->assertSessionHas('error');

    expect($site->fresh()->billing_status)->toBe('exempt');
});

test('the billing page shows a customer their deals and the discount', function (): void {
    $owner = User::factory()->create();
    $team = Team::factory()->create(['name' => 'Acme']);
    Site::factory()->for($owner)->create(['billing_status' => 'active', 'name' => 'Shop']);
    Site::factory()->for($owner)->create(['billing_status' => 'active', 'team_id' => $team->id]);
    giveDeal($owner, ['kind' => 'percent', 'percent_off' => 20, 'ends_at' => now()->addMonths(2)]);
    giveDeal($team, ['kind' => 'free']);

    $this->actingAs($owner)->get(route('workspace.billing'))
        ->assertOk()
        ->assertSee('Your deals')
        ->assertSee('20% off')
        ->assertSee('On every site you own')
        ->assertSee('Ends ' . now()->addMonths(2)->format('j M Y'))
        ->assertSee('On sites in Acme')
        ->assertSee('− £5.00 discount')
        ->assertDontSee('Test deal');
});

test('a free site says so on its plan in settings', function (): void {
    $owner = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($owner)->create(['billing_status' => 'active']);
    giveDeal($site, ['kind' => 'free', 'ends_at' => now()->addMonths(6)]);

    $this->actingAs($owner)->get(route('sites.settings', $site->slug))
        ->assertOk()
        ->assertSee('data-plan-free', false)
        ->assertSee('courtesy of Lifna')
        ->assertSee('Free until ' . now()->addMonths(6)->format('j M Y'));
});

test('a discounted site shows its price and the deal on its plan in settings', function (): void {
    $owner = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($owner)->create(['billing_status' => 'active']);
    giveDeal($owner, ['kind' => 'percent', 'percent_off' => 20]);

    $this->actingAs($owner)->get(route('sites.settings', $site->slug))
        ->assertOk()
        ->assertSee('£20/mo')
        ->assertSee('£25/mo')
        ->assertSee('data-plan-deal', false)
        ->assertSee('20% off')
        ->assertSee('no end date');
});

test('existing free sites get a free deal so they stay free', function (): void {
    $migration = require database_path('migrations/2026_12_17_150200_backfill_free_deals_for_exempt_sites.php');
    $free = Site::factory()->create(['billing_status' => 'exempt']);
    $paid = Site::factory()->create(['billing_status' => 'active']);

    $migration->up();
    $migration->up();

    expect(BillingDeal::count())->toBe(1)
        ->and(BillingDeal::sole()->dealable->is($free))->toBeTrue()
        ->and(app(BillingDealResolver::class)->effectiveFor($paid))->toBeNull();
});

test('the sites list links to a discount form filled in for the site', function (): void {
    $admin = dealAdmin();
    Site::factory()->create(['slug' => 'pottery', 'billing_status' => 'free']);
    $url = route('admin.billing-deals', ['target_type' => 'site', 'target' => 'pottery', 'kind' => 'percent']);

    $this->actingAs($admin)->get(route('admin.sites'))->assertOk()->assertSee($url)->assertSee('Add discount…');

    $html = $this->actingAs($admin)->get($url)->assertOk()->getContent();
    expect($html)->toContain('value="pottery"')
        ->toMatch('/name="target_type" value="site"\s+checked/')
        ->toMatch('/name="kind" value="percent"\s+checked/');
});

test('the deals form ignores prefill values it does not know', function (): void {
    $html = $this->actingAs(dealAdmin())
        ->get(route('admin.billing-deals', ['target_type' => 'planet', 'kind' => 'x']))
        ->assertOk()->getContent();

    expect($html)->toMatch('/name="target_type" value="customer"\s+checked/')
        ->toMatch('/name="kind" value="free"\s+checked/');
});

test('the sites list shows each discount and where it comes from', function (): void {
    $admin = dealAdmin();
    $owner = User::factory()->create();
    Site::factory()->for($owner)->create(['billing_status' => 'active']);
    $own = Site::factory()->for($owner)->create(['billing_status' => 'active']);
    giveDeal($owner, ['kind' => 'percent', 'percent_off' => 20], $admin);
    giveDeal($own, ['kind' => 'fixed', 'amount_off_pence' => 500, 'ends_at' => now()->addMonths(3)], $admin);

    $this->actingAs($admin)->get(route('admin.sites'))
        ->assertOk()
        ->assertSeeInOrder(['20% off', 'Given to the customer'])
        ->assertSee('£5.00 off per site each month')
        ->assertSee('Until ' . now()->addMonths(3)->format('j M Y'))
        ->assertSee('Change discount…');
});

test('the sites list offers no discount on free or server-billed sites', function (string $status): void {
    $admin = dealAdmin();
    $owner = User::factory()->create();
    Site::factory()->for($owner)->create(['billing_status' => $status]);
    giveDeal($owner, ['kind' => 'percent', 'percent_off' => 20], $admin);
    Site::query()->update(['billing_status' => $status]);

    $this->actingAs($admin)->get(route('admin.sites'))
        ->assertOk()
        ->assertDontSee('Add discount…')
        ->when($status === 'server', fn ($response) => $response->assertDontSee('20% off'));
})->with(['exempt', 'server']);

test('reading deals for a list of sites matches reading them one by one', function (): void {
    $owner = User::factory()->create();
    $team = Team::factory()->create();
    $agency = Agency::factory()->create(['discount_status' => 'approved', 'discount_percent' => 10]);
    $sites = collect([
        Site::factory()->for($owner)->create(),
        Site::factory()->for($owner)->create(['team_id' => $team->id]),
        Site::factory()->create(['agency_id' => $agency->id]),
        Site::factory()->create(),
    ]);
    giveDeal($owner, ['kind' => 'percent', 'percent_off' => 15]);
    giveDeal($team, ['kind' => 'percent', 'percent_off' => 30]);

    $labels = array_map(fn (?BillingDeal $deal): ?string => $deal?->label(), app(BillingDealResolver::class)->effectiveForMany($sites));

    expect(array_values($labels))->toBe(['15% off', '30% off', '10% off', null]);
});

test('the accounts list links to a discount form filled in for the customer', function (): void {
    User::factory()->create(['email' => 'charity@example.com']);

    $this->actingAs(dealAdmin())->get(route('admin.users'))
        ->assertOk()
        ->assertSee(route('admin.billing-deals', ['target_type' => 'customer', 'target' => 'charity@example.com', 'kind' => 'percent']));
});

test('a fixed price sets what a site pays and holds when the standard price goes up', function (): void {
    $deal = new BillingDeal(['kind' => 'price', 'price_pence' => 1500]);

    expect($deal->label())->toBe('£15.00 per site each month')
        ->and($deal->discountPence(2500))->toBe(1000)
        ->and($deal->discountPence(3000))->toBe(1500)
        ->and($deal->discountPence(1200))->toBe(0);
});

test('an admin can give a site a fixed price and Stripe takes off the difference', function (): void {
    $calls = fakeCouponStripe();
    $owner = subscribedOwner();
    $site = Site::factory()->for($owner)->create(['slug' => 'pottery', 'billing_status' => 'active']);
    Site::factory()->for($owner)->create(['billing_status' => 'active']);

    $this->actingAs(dealAdmin())->post(route('admin.billing-deals.store'), [
        'target_type' => 'site',
        'target' => 'pottery',
        'kind' => 'price',
        'price' => '15.50',
        'duration' => 'forever',
        'reason' => 'Agreed price',
    ])->assertRedirect(route('admin.billing-deals'))->assertSessionHas('success', "£15.50 per site each month given to {$site->name}.");

    app(LivePlanSubscriptionService::class)->syncDiscount($owner->fresh());

    expect(BillingDeal::sole()->price_pence)->toBe(1550)
        ->and($owner->fresh()->live_plan_coupon_id)->toBe('lifna_discount_950_gbp')
        ->and($calls->getArrayCopy())->toContain(['subscriptions.update', 'sub_deal', ['discounts' => [['coupon' => 'lifna_discount_950_gbp']]]]);
});

test('a fixed price must be above zero and below the standard price', function (?string $price): void {
    Site::factory()->create(['slug' => 'pottery']);

    $this->actingAs(dealAdmin())->post(route('admin.billing-deals.store'), [
        'target_type' => 'site',
        'target' => 'pottery',
        'kind' => 'price',
        'price' => $price,
        'duration' => 'forever',
        'reason' => 'Agreed price',
    ])->assertSessionHasErrors(['price']);

    expect(BillingDeal::count())->toBe(0);
})->with([null, '0', '25', '40']);

test('customers see their fixed price in settings and on the billing page', function (): void {
    $owner = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($owner)->create(['billing_status' => 'active']);
    giveDeal($site, ['kind' => 'price', 'price_pence' => 1500]);

    $this->actingAs($owner)->get(route('sites.settings', $site->slug))->assertOk()->assertSee('£15/mo')->assertSee('£15.00 per site each month');
    $this->actingAs($owner)->get(route('workspace.billing'))->assertOk()->assertSee('£15.00 per site each month')->assertSee('− £10.00 discount');
});
