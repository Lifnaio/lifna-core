<?php

declare(strict_types=1);

use App\Enums\SizeScheduleStatus;
use App\Enums\TeamRole;
use App\Models\Action;
use App\Models\Agency;
use App\Models\Environment;
use App\Models\Server;
use App\Models\ServerBillingPeriod;
use App\Models\ServerInvoice;
use App\Models\ServerSizeSchedule;
use App\Models\ServerTransfer;
use App\Models\Site;
use App\Models\Team;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\ServerTransferAnsweredNotification;
use App\Notifications\ServerTransferOfferNotification;
use App\Services\Billing\ServerInvoiceService;
use App\Services\Billing\Workspaces\SubscriptionGateway;
use App\Services\Billing\Workspaces\WorkspaceSubscriptions;
use App\Services\ServerTransferService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\Support\FakeSubscriptionGateway;

beforeEach(function (): void {
    config(['lifna.pod.enabled' => true]);
    Notification::fake();
    $this->owner = User::factory()->create(['name' => 'Priya Owner']);
    $this->other = User::factory()->create(['name' => 'Sam Taker', 'email' => 'sam@example.com']);
    $this->server = Server::factory()->create(['name' => 'server-1', 'user_id' => $this->owner->id, 'own_cost_pence' => 900]);
});

function transferTeam(string $name, User $user, TeamRole $role = TeamRole::Owner): Team
{
    $team = Team::create(['name' => $name, 'slug' => Illuminate\Support\Str::slug($name)]);
    $team->members()->attach($user, ['role' => $role->value]);

    return $team;
}

/** @param  array<string, mixed>  $with */
function siteOn(Server $server, User $user, array $with = []): Site
{
    $site = Site::factory()->create(['user_id' => $user->id, 'hosting' => 'dedicated', 'server_id' => $server->id, 'billing_status' => 'server', ...$with]);
    Environment::factory()->create(['site_id' => $site->id, 'server_id' => $server->id, 'type' => 'production']);

    return $site;
}

/** The link in the email the new owner got. */
function offerToken(): string
{
    $token = null;
    Notification::assertSentOnDemand(ServerTransferOfferNotification::class, function (ServerTransferOfferNotification $mail) use (&$token): bool {
        $token = basename((string) $mail->toMail((object) [])->actionUrl);

        return true;
    });

    return (string) $token;
}

test('an owner moves a server and its sites to their team', function (): void {
    $team = transferTeam('Studio', $this->owner);
    $member = User::factory()->create();
    $team->members()->attach($member, ['role' => TeamRole::Developer->value]);
    $site = siteOn($this->server, $this->owner);
    $this->actingAs($member)->get(route('servers.show', $this->server))->assertNotFound();

    $this->actingAs($this->owner)->get(route('servers.transfer', $this->server))->assertOk()->assertSee('Studio')->assertSee($site->name);
    $this->post(route('servers.transfer.store', $this->server), ['to' => (string) Workspace::forTeam($team)->id])
        ->assertRedirect(route('servers.show', $this->server))->assertSessionHas('current_team_id', $team->id);

    expect($this->server->fresh()?->workspace_id)->toBe(Workspace::forTeam($team)->id)
        ->and($this->server->fresh()?->own_cost_pence)->toBe(900)
        ->and($site->fresh()?->team_id)->toBe($team->id)
        ->and($site->fresh()?->user_id)->toBe($this->owner->id)
        ->and($this->server->fresh()?->acceptsSite($site->fresh()))->toBeTrue()
        ->and(Action::where('type', 'ownership_change')->where('site_id', $site->id)->sole()->status)->toBe('success')
        ->and(ServerTransfer::sole()->status)->toBe('completed');
    $this->actingAs($member)->get(route('servers.show', $this->server))->assertOk();
});

test('a team owner takes a team server back, including sites others created', function (): void {
    $team = transferTeam('Studio', $this->owner);
    $colleague = User::factory()->create();
    $team->members()->attach($colleague, ['role' => TeamRole::Developer->value]);
    $this->server->update(['workspace_id' => Workspace::forTeam($team)->id]);
    $site = siteOn($this->server, $colleague, ['team_id' => $team->id]);

    app(ServerTransferService::class)->move($this->server, $this->owner, Workspace::forUser($this->owner));

    expect($site->fresh()?->only('team_id', 'user_id'))->toBe(['team_id' => null, 'user_id' => $this->owner->id])
        ->and($colleague->can('view', $site->fresh()))->toBeFalse();
});

test('only the person or a team owner can give a server away', function (): void {
    $this->actingAs($this->other)->get(route('servers.transfer', $this->server))->assertNotFound();
    $this->post(route('servers.transfer.store', $this->server), ['to' => 'person', 'email' => 'x@example.com'])->assertNotFound();
    $this->delete(route('servers.transfer.destroy', $this->server))->assertNotFound();

    $team = transferTeam('Studio', $this->owner);
    $team->members()->attach($this->other, ['role' => TeamRole::Admin->value]);
    $this->server->update(['workspace_id' => Workspace::forTeam($team)->id]);
    $this->get(route('servers.transfer', $this->server))->assertNotFound();
    $this->get(route('servers.show', $this->server))->assertOk()->assertDontSee('Move to a new owner');
    $this->actingAs($this->owner)->get(route('servers.show', $this->server))->assertSee('Move to a new owner');
});

test('a server can\'t be pushed into a workspace the person doesn\'t manage', function (): void {
    $theirs = Workspace::forUser($this->other);
    $viewed = Workspace::forTeam(transferTeam('Watched', $this->owner, TeamRole::Developer));

    foreach ([$theirs, $viewed] as $workspace) {
        $this->actingAs($this->owner)->post(route('servers.transfer.store', $this->server), ['to' => (string) $workspace->id])->assertSessionHasErrors('to');
        expect(fn () => app(ServerTransferService::class)->move($this->server, $this->owner, $workspace))->toThrow(App\Exceptions\ServerTransferException::class);
    }
    expect($this->server->fresh()?->user_id)->toBe($this->owner->id);
});

test('someone else gets the server only once they accept', function (): void {
    $site = siteOn($this->server, $this->owner, ['git_token' => 'gho_owner_secret']);
    $this->actingAs($this->owner)->post(route('servers.transfer.store', $this->server), ['to' => 'person', 'email' => 'Sam@Example.com'])
        ->assertSessionHas('success')->assertSessionMissing('demo_offer_link');
    $token = offerToken();
    expect($this->server->fresh()?->user_id)->toBe($this->owner->id);
    $this->get(route('servers.transfer', $this->server))->assertSee('Offered to sam@example.com');

    // The present owner can't answer for them, and doesn't get to see their workspaces.
    $this->get(route('server-offers.show', $token))->assertOk()->assertSee('This offer is for another account');
    $this->post(route('server-offers.accept', $token), ['to' => (string) Workspace::forUser($this->owner)->id])->assertSessionHasErrors('to');

    $this->actingAs($this->other)->get(route('server-offers.show', $token))->assertOk()->assertSee($site->name)->assertSee('Accept server');
    $this->post(route('server-offers.accept', $token), ['to' => (string) Workspace::forUser($this->other)->id])->assertRedirect(route('servers.show', $this->server));

    expect($this->server->fresh()?->only('user_id', 'workspace_id', 'own_cost_pence'))
        ->toBe(['user_id' => $this->other->id, 'workspace_id' => Workspace::forUser($this->other)->id, 'own_cost_pence' => null])
        ->and($site->fresh()?->user_id)->toBe($this->other->id)
        ->and($site->fresh()?->getGitTokenDecrypted())->toBeNull()
        ->and($this->owner->can('view', $site->fresh()))->toBeFalse();
    Notification::assertSentTo($this->owner, ServerTransferAnsweredNotification::class, fn (ServerTransferAnsweredNotification $mail): bool => $mail->accepted);
    $this->get(route('server-offers.show', $token))->assertSee('no longer open');
    $this->actingAs($this->owner)->get(route('servers.show', $this->server))->assertNotFound();
});

test('declining, cancelling, replacing and expiry all close an offer', function (): void {
    $service = app(ServerTransferService::class);
    $mine = Workspace::forUser($this->other);

    [$declined, $token] = $service->offer($this->server, $this->owner, 'sam@example.com');
    $this->actingAs($this->other)->post(route('server-offers.decline', $token))->assertRedirect(route('servers.index'));
    expect($declined->fresh()?->status)->toBe('declined');
    Notification::assertSentTo($this->owner, ServerTransferAnsweredNotification::class, fn (ServerTransferAnsweredNotification $mail): bool => ! $mail->accepted);

    [$replaced] = $service->offer($this->server, $this->owner, 'sam@example.com');
    [$cancelled] = $service->offer($this->server, $this->owner, 'sam@example.com');
    expect($replaced->fresh()?->status)->toBe('cancelled');
    $this->actingAs($this->owner)->delete(route('servers.transfer.destroy', $this->server))->assertSessionHas('success');
    [$expired] = $service->offer($this->server, $this->owner, 'sam@example.com');
    $this->travel(8)->days();

    foreach ([$declined, $replaced, $cancelled, $expired] as $offer) {
        expect(fn () => $service->accept($offer, $this->other, $mine))->toThrow(App\Exceptions\ServerTransferException::class, 'no longer open');
    }
    expect($this->server->fresh()?->user_id)->toBe($this->owner->id);
});

test('an offer dies with the authority of whoever made it', function (): void {
    $team = transferTeam('Studio', $this->owner);
    $team->members()->attach(User::factory()->create(), ['role' => TeamRole::Owner->value]);
    $this->server->update(['workspace_id' => Workspace::forTeam($team)->id]);
    [$offer] = app(ServerTransferService::class)->offer($this->server, $this->owner, 'sam@example.com');
    $team->members()->detach($this->owner);

    expect(fn () => app(ServerTransferService::class)->accept($offer, $this->other, Workspace::forUser($this->other)))
        ->toThrow(App\Exceptions\ServerTransferException::class, 'no longer open');
});

test('sites that can\'t follow stop the move and nothing changes', function (Closure $arrange, string $reason): void {
    $site = $arrange($this->server, $this->owner);
    [$offer] = app(ServerTransferService::class)->offer($this->server, $this->owner, 'sam@example.com');

    expect(fn () => app(ServerTransferService::class)->accept($offer, $this->other, Workspace::forUser($this->other)))
        ->toThrow(App\Exceptions\ServerTransferException::class, $reason);
    expect($this->server->fresh()?->user_id)->toBe($this->owner->id)
        ->and($site->fresh()?->user_id)->toBe($this->owner->id)
        ->and($offer->fresh()?->status)->toBe('pending');
})->with([
    'per-site plan' => [fn (Server $server, User $owner): Site => siteOn($server, $owner, ['billing_status' => 'active']), 'older per-site plan'],
    'agency account' => [fn (Server $server, User $owner): Site => siteOn($server, $owner, ['agency_id' => Agency::factory()->create(['owner_id' => $owner->id])->id]), 'agency account'],
    'another server' => [function (Server $server, User $owner): Site {
        $site = siteOn($server, $owner);
        Environment::factory()->create(['site_id' => $site->id, 'type' => 'preview', 'name' => 'pr-1', 'slug' => 'pr-1', 'server_id' => Server::factory()->create(['name' => 'server-2', 'user_id' => $owner->id])->id]);

        return $site;
    }, 'also runs on server-2'],
    'another workspace' => [fn (Server $server, User $owner): Site => siteOn($server, $owner, ['team_id' => transferTeam('Elsewhere', $owner)->id]), 'different workspace'],
]);

test('a server waits while it is ordered, resizing or a site is moving off it', function (): void {
    $service = app(ServerTransferService::class);
    $site = siteOn($this->server, $this->owner);
    expect($service->refusal($this->server))->toBeNull();

    $action = Action::create(['site_id' => $site->id, 'type' => 'move', 'status' => 'running', 'message' => 'Moving']);
    expect($service->refusal($this->server))->toContain('is moving to another server');
    $action->update(['status' => 'success']);
    $this->server->update(['resizing_to' => 'cx42']);
    expect($service->refusal($this->server))->toContain('being resized');
    $this->actingAs($this->owner)->get(route('servers.transfer', $this->server))->assertOk()->assertSee('being resized');
    $this->server->update(['resizing_to' => null, 'ordered_at' => now(), 'status' => 'pending']);
    expect($service->refusal($this->server))->toContain('still an order');
});

test('a name already used in the new workspace is changed', function (): void {
    $team = transferTeam('Studio', $this->owner);
    Server::factory()->create(['name' => 'server-1', 'user_id' => $this->owner->id, 'workspace_id' => Workspace::forTeam($team)->id]);
    app(ServerTransferService::class)->move($this->server, $this->owner, Workspace::forTeam($team));

    expect($this->server->fresh()?->name)->toBe('server-2');
});

test('the new workspace\'s plan needs room', function (): void {
    config(['lifna.plans.billing_enabled' => true]);
    $team = transferTeam('Studio', $this->owner);
    $site = siteOn($this->server, $this->owner);

    $this->actingAs($this->owner)->get(route('servers.transfer', $this->server))->assertSee('Choose a plan before adding a server');
    $this->post(route('servers.transfer.store', $this->server), ['to' => (string) Workspace::forTeam($team)->id])->assertSessionHas('error');
    expect($this->server->fresh()?->workspace_id)->toBe(Workspace::forUser($this->owner)->id)
        ->and($site->fresh()?->team_id)->toBeNull()
        ->and(ServerTransfer::count())->toBe(0);

    Workspace::forTeam($team)->update(['approved_servers' => 1]);
    App\Models\WorkspaceSubscription::query()->forceCreate(['workspace_id' => Workspace::forTeam($team)->id, 'plan_key' => 'starter', 'price_pence' => 1000, 'currency' => 'GBP', 'servers' => 1, 'status' => 'active']);
    $this->post(route('servers.transfer.store', $this->server), ['to' => (string) Workspace::forTeam($team)->id])->assertSessionHas('success');
    expect($this->server->fresh()?->workspace_id)->toBe(Workspace::forTeam($team)->id);
});

test('each owner pays for their own days, and nobody pays for the same day twice', function (bool $someoneElse): void {
    config([
        'lifna.exchange_rates_url' => 'https://rates.test/v1',
        'lifna.plans.tiers.professional.stripe_price_id' => 'price_professional',
        'lifna.server_billing' => ['management_percent' => 0, 'management_minimum_pence' => 0, 'cover_margin_percent' => 40, 'cover_partner_cost_pence' => 10000, 'vat_percent' => 20],
    ]);
    Http::fake(['rates.test/*' => Http::response(['base' => 'EUR', 'date' => '2026-12-01', 'rates' => ['GBP' => 1.0]])]);
    $gateway = new FakeSubscriptionGateway;
    app()->instance(SubscriptionGateway::class, $gateway);

    $this->travelTo('2026-10-01 09:00');
    $server = Server::factory()->dedicatedFor($this->owner, 3000)->create();
    $taker = $someoneElse ? $this->other : $this->owner;
    $to = Workspace::forTeam(transferTeam('Studio', $taker));

    $this->travelTo('2026-11-11 15:00');
    if ($someoneElse) {
        [$offer] = app(ServerTransferService::class)->offer($server, $this->owner, 'sam@example.com');
        app(ServerTransferService::class)->accept($offer, $taker, $to);
    } else {
        app(ServerTransferService::class)->move($server, $this->owner, $to);
    }
    expect(ServerBillingPeriod::where('server_id', $server->id)->whereNull('ends_at')->sole()->workspace_id)->toBe($to->id);
    // The team has its own card, so its days go on a separate invoice from the person's.
    $to->update(['stripe_id' => 'cus_ws']);
    app(WorkspaceSubscriptions::class)->sync($gateway->put('sub_1', []));

    $this->travelTo('2026-12-01');
    $service = app(ServerInvoiceService::class);
    $month = CarbonImmutable::parse('2026-11-01');
    $first = $service->build($this->owner, $month);
    $first?->update(['status' => 'sent']);
    $second = $service->build($taker, $month, $to);

    expect($first?->lines->sole()->only('days_billed', 'server_cost_pence'))->toBe(['days_billed' => 10, 'server_cost_pence' => 1000])
        ->and($second?->lines->sole()->only('days_billed', 'server_cost_pence'))->toBe(['days_billed' => 20, 'server_cost_pence' => 2000])
        ->and(ServerInvoice::sum('server_cost_pence'))->toEqual(3000);
})->with(['to someone else' => true, 'to the same person\'s team' => false]);

test('the price names VAT only when Lifna charges it', function (string $mode, bool $mentioned): void {
    config(['lifna.plans.tax_mode' => $mode]);
    transferTeam('Studio', $this->owner);
    $server = Server::factory()->create(['provider' => 'hetzner', 'user_id' => $this->owner->id, 'monthly_price_pence' => 779]);
    $page = $this->actingAs($this->owner)->get(route('servers.transfer', $server))->assertOk()->assertSee('£7.79 a month');

    $mentioned ? $page->assertSee('before VAT') : $page->assertDontSee('VAT');
})->with([['vat_rate', true], ['none', false]]);

function plannedSize(Server $server, SizeScheduleStatus $status, int $startsInDays): ServerSizeSchedule
{
    return $server->sizeSchedules()->create([
        'user_id' => $server->user_id, 'to_server_type' => 'cx42', 'from_server_type' => 'cx22', 'status' => $status,
        'starts_at' => now()->addDays($startsInDays), 'ends_at' => now()->addDays($startsInDays + 2),
    ]);
}

test('a new owner doesn\'t inherit bigger sizes planned for later, but one under way still comes down', function (): void {
    $planned = plannedSize($this->server, SizeScheduleStatus::Scheduled, 7);
    $up = plannedSize($this->server, SizeScheduleStatus::Up, -1);
    $this->actingAs($this->owner)->get(route('servers.transfer', $this->server))->assertSee('bigger sizes planned for later are cancelled');
    $this->post(route('servers.transfer.store', $this->server), ['to' => 'person', 'email' => 'sam@example.com']);
    $token = offerToken();
    expect($planned->fresh()?->status)->toBe(SizeScheduleStatus::Scheduled);

    $this->actingAs($this->other)->get(route('server-offers.show', $token))->assertSee('due back down to cx22');
    $this->post(route('server-offers.accept', $token), ['to' => (string) Workspace::forUser($this->other)->id])->assertSessionHasNoErrors();

    expect($planned->fresh()?->status)->toBe(SizeScheduleStatus::Cancelled)
        ->and($up->fresh()?->status)->toBe(SizeScheduleStatus::Up);
});

test('planned sizes stay when the same person moves the server', function (): void {
    $planned = plannedSize($this->server, SizeScheduleStatus::Scheduled, 7);
    $team = transferTeam('Studio', $this->owner);

    app(ServerTransferService::class)->move($this->server, $this->owner, Workspace::forTeam($team));

    expect($planned->fresh()?->status)->toBe(SizeScheduleStatus::Scheduled);
});
