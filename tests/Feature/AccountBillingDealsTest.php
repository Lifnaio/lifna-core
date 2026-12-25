<?php

declare(strict_types=1);

use App\Models\BillingDeal;
use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use App\Models\Workspace;
use App\Services\BillingDealService;
use Spatie\Permission\Models\Role;

function accountDealAdmin(): User
{
    Role::findOrCreate('admin', 'web');
    $admin = User::factory()->create(['account_type' => 'admin']);
    $admin->assignRole('admin');

    return $admin;
}

function siteDealFor(Site $site, array $terms = ['kind' => 'free']): BillingDeal
{
    $deal = new BillingDeal($terms + ['reason' => 'Older site deal']);
    $deal->dealable()->associate($site);
    $deal->save();

    return $deal;
}

function siteDealMigration(): object
{
    return require database_path('migrations/2026_12_25_100000_move_site_billing_deals_to_accounts.php');
}

test('the accounts list shows, gives and ends a person\'s free billing', function (): void {
    $admin = accountDealAdmin();
    $free = User::factory()->create(['email' => 'free@example.com']);
    User::factory()->create(['email' => 'paying@example.com']);
    $deal = app(BillingDealService::class)->give($free, ['kind' => 'free', 'reason' => 'Charity'], $admin);

    $this->actingAs($admin)->get(route('admin.users', ['q' => 'free@example.com']))->assertOk()
        ->assertSee('Free plan')->assertSee('No end date')
        ->assertSee('Change free billing or discount…')
        ->assertSee(route('admin.billing-deals.end', $deal));
    $this->actingAs($admin)->get(route('admin.users', ['q' => 'paying@example.com']))->assertOk()
        ->assertDontSee('Free plan')
        ->assertSee(route('admin.billing-deals', ['target_type' => 'customer', 'target' => 'paying@example.com']));
    $this->actingAs($admin)->get(route('admin.users', ['status' => 'discounted']))->assertOk()
        ->assertSee('free@example.com')->assertDontSee('paying@example.com');

    $this->actingAs($admin)->from(route('admin.users'))->post(route('admin.billing-deals.end', $deal))->assertRedirect(route('admin.users'));
    expect($deal->fresh()->isActive())->toBeFalse();
});

test('the teams list shows each team\'s owner and discount and leads to giving one', function (): void {
    $admin = accountDealAdmin();
    $team = Team::factory()->create(['name' => 'Acme', 'slug' => 'acme']);
    $team->members()->attach(User::factory()->create(['email' => 'boss@example.com']), ['role' => 'owner']);
    $team->members()->attach(User::factory()->create(['email' => 'helper@example.com']), ['role' => 'developer']);
    $other = Team::factory()->create(['name' => 'Birch', 'slug' => 'birch']);
    app(BillingDealService::class)->give($team, ['kind' => 'percent', 'percent_off' => 25, 'reason' => 'Partner'], $admin);

    $this->actingAs($admin)->get(route('admin.teams'))->assertOk()
        ->assertSee('boss@example.com')->assertDontSee('helper@example.com')
        ->assertSee('25% off')
        ->assertSee(route('admin.billing-deals', ['target_type' => 'team', 'target' => 'birch']));
    $this->actingAs($admin)->get(route('admin.teams', ['discounted' => 1]))->assertOk()
        ->assertSee('Acme')->assertDontSee($other->name);
    $this->actingAs($admin)->get(route('admin.teams', ['q' => 'helper@example.com']))->assertOk()
        ->assertSee('Acme')->assertDontSee($other->name);
});

test('customers cannot open the admin teams list', function (): void {
    $this->actingAs(User::factory()->create(['account_type' => 'customer']))->get(route('admin.teams'))->assertForbidden();
});

test('free sites hand their free billing to their owner or team and stay free', function (): void {
    $owner = User::factory()->create();
    $team = Team::factory()->create();
    $own = Site::factory()->for($owner)->count(2)->create(['billing_status' => 'exempt']);
    $teams = Site::factory()->for($owner)->create(['billing_status' => 'exempt', 'team_id' => $team->id]);
    Site::factory()->for($owner)->create(['billing_status' => 'server']);
    $trial = Site::factory()->for($owner)->create(['billing_status' => 'free', 'status' => 'billing_required']);
    foreach ([...$own, $teams] as $site) {
        siteDealFor($site);
    }

    siteDealMigration()->up();
    siteDealMigration()->up();

    $deals = app(BillingDealService::class);
    expect($deals->activeDealOn($owner)->isFree())->toBeTrue()
        ->and($deals->activeDealOn($team)->isFree())->toBeTrue()
        ->and(BillingDeal::query()->active()->count())->toBe(2)
        ->and($trial->fresh())->billing_status->toBe('exempt')->status->toBe('active');

    $deals->apply(Site::all());
    foreach ([...$own, $teams] as $site) {
        expect($site->fresh()->billing_status)->toBe('exempt');
    }

    siteDealMigration()->down();
    expect($deals->activeDealOn($owner))->toBeNull()
        ->and($deals->activeDealOn($team))->toBeNull()
        ->and($deals->activeDealOn($own[0])->isFree())->toBeTrue()
        ->and($deals->activeDealOn($teams)->isFree())->toBeTrue();
});

test('a site\'s deal stays put when moving it would change a bill', function (Closure $setUp): void {
    $owner = User::factory()->create();
    $deal = siteDealFor(Site::factory()->for($owner)->create(['billing_status' => 'exempt']));
    $setUp($owner);
    $before = BillingDeal::query()->active()->count();

    siteDealMigration()->up();

    expect($deal->fresh()->isActive())->toBeTrue()->and(BillingDeal::query()->active()->count())->toBe($before);
})->with([
    'another site is paying' => fn (User $owner) => Site::factory()->for($owner)->create(['billing_status' => 'active']),
    'another site has different terms' => fn (User $owner): BillingDeal => siteDealFor(Site::factory()->for($owner)->create(['billing_status' => 'active']), ['kind' => 'percent', 'percent_off' => 20]),
    'the account has a smaller deal' => fn (User $owner) => app(BillingDealService::class)->give($owner, ['kind' => 'percent', 'percent_off' => 10, 'reason' => 'Small'], accountDealAdmin()),
    'the account\'s own free billing ends sooner' => fn (User $owner) => app(BillingDealService::class)->give($owner, ['kind' => 'free', 'ends_at' => now()->addMonth(), 'reason' => 'Short'], accountDealAdmin()),
    'the account pays for a plan' => fn (User $owner) => Workspace::firstOrCreate(['user_id' => $owner->id])->subscriptions()->create([
        'plan_key' => 'starter', 'price_pence' => 1500, 'currency' => 'gbp', 'servers' => 1, 'status' => 'active', 'stripe_subscription_id' => 'sub_paid',
    ]),
]);

test('a site\'s deal ends when its owner already has the same or better free billing', function (): void {
    $owner = User::factory()->create();
    $given = app(BillingDealService::class)->give($owner, ['kind' => 'free', 'reason' => 'Given'], accountDealAdmin());
    $deal = siteDealFor(Site::factory()->for($owner)->create(['billing_status' => 'exempt']), ['kind' => 'free', 'ends_at' => now()->addYear()]);

    siteDealMigration()->up();

    expect($deal->fresh()->isActive())->toBeFalse()->and(BillingDeal::query()->active()->sole()->is($given))->toBeTrue();
});
