<?php

use App\Enums\SizeScheduleStatus;
use App\Jobs\ResizeServerJob;
use App\Models\Action;
use App\Models\Environment;
use App\Models\Server;
use App\Models\ServerBillingPeriod;
use App\Models\ServerSizeSchedule;
use App\Models\User;
use App\Notifications\ServerSizeScheduleNotification as Mail;
use App\Services\Billing\ServerInvoiceService;
use App\Services\Infrastructure\ServerCatalogue;
use App\Services\Infrastructure\ServerResizeService;
use App\Services\Infrastructure\ServerSizeScheduleService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

beforeEach(function (): void {
    config([
        'lifna.pod.enabled' => true,
        'lifna.hetzner.api_token' => 'hcloud-test-token',
        'lifna.hetzner.api_url' => 'https://api.hetzner.test/v1',
    ]);
    Sleep::fake();
    Notification::fake();
    $this->travelTo('2027-03-01 09:00:00');
    $this->available = true;
    $this->changeTypeStatus = 201;
    $this->user = User::factory()->create();

    $size = fn (string $name, int $cores, float $memory, int $disk, int $price): array => [
        'name' => $name, 'label' => strtoupper($name), 'family' => 'Shared vCPU', 'cores' => $cores, 'memory_gb' => $memory, 'disk_gb' => $disk,
        'cost_pence' => ['fsn1' => $price], 'price_pence' => ['fsn1' => $price], 'provider_cost' => ['fsn1' => ['minor' => $price, 'currency' => 'GBP']], 'cost_breakdown' => [], 'price_breakdown' => [],
    ];
    $this->partialMock(ServerCatalogue::class, fn ($mock) => $mock->shouldReceive('options')->andReturn([
        'regions' => [['name' => 'fsn1', 'city' => 'Falkenstein', 'country' => 'DE']],
        'sizes' => [$size('cx23', 2, 4, 40, 1500), $size('cx33', 4, 8, 80, 2200), $size('cx43', 8, 16, 160, 5300), $size('cx53', 16, 32, 320, 9000)],
    ]));

    $ok = fn () => Http::response(['action' => ['id' => 1, 'status' => 'success']], 201);
    Http::fake([
        'api.hetzner.test/v1/server_types*' => fn () => Http::response(['server_types' => [['locations' => [['name' => 'nbg1', 'available' => false], ['name' => 'fsn1', 'available' => $this->available]]]]]),
        'api.hetzner.test/v1/servers/4242/actions/change_type' => fn () => $this->changeTypeStatus === 201 ? $ok() : Http::response(['error' => ['code' => 'resource_unavailable', 'message' => 'no room']], $this->changeTypeStatus),
        'api.hetzner.test/v1/servers/4242/actions/*' => $ok,
        'api.hetzner.test/v1/servers/4242' => Http::response(['server' => ['id' => 4242, 'status' => 'off']]),
    ]);
    $this->server = Server::factory()->create([
        'name' => 'shop-server', 'provider' => 'hetzner', 'provider_server_id' => '4242', 'provider_location' => 'fsn1', 'provider_server_type' => 'cx33',
        'monthly_price_pence' => 2200, 'monthly_cost_minor' => 2200, 'cost_currency' => 'GBP', 'user_id' => $this->user->id,
        'capacity' => ['disk_bytes' => 76 * 1024 ** 3],
    ]);
});

function planSpell(string $starts = '2027-03-04 18:00', string $ends = '2027-03-06 06:00', string $size = 'cx43'): ServerSizeSchedule
{
    return app(ServerSizeScheduleService::class)->plan(test()->server, test()->user, $size, now()->parse($starts), now()->parse($ends), 'UTC');
}

function tick(string $at): void
{
    test()->travelTo($at);
    // The first run starts a move and the next one sees how it went.
    test()->artisan('lifna:run-server-size-schedules')->assertSuccessful();
    test()->artisan('lifna:run-server-size-schedules')->assertSuccessful();
}

function restarts(): int
{
    return collect(Http::recorded())->filter(fn (array $pair): bool => str_ends_with((string) $pair[0]->url(), '/actions/shutdown'))->count();
}

function wasTold(string $event, int $times = 1): void
{
    expect(Notification::sent(test()->user, Mail::class, fn (Mail $mail): bool => $mail->event === $event && $mail->toMail(test()->user)->subject !== ''))->toHaveCount($times);
}

test('a server goes up at the time set and back down at the other', function (): void {
    $spell = planSpell();

    tick('2027-03-04 17:59:00');
    expect($this->server->fresh()->provider_server_type)->toBe('cx33')->and(restarts())->toBe(0);

    tick('2027-03-04 18:00:00');
    expect($this->server->fresh()->provider_server_type)->toBe('cx43')->and($spell->fresh()->status)->toBe(SizeScheduleStatus::Up);
    wasTold(Mail::WENT_UP);

    tick('2027-03-06 05:59:00');
    expect(restarts())->toBe(1);

    tick('2027-03-06 06:00:00');
    expect($this->server->fresh()->provider_server_type)->toBe('cx33')
        ->and($this->server->fresh()->monthly_price_pence)->toBe(2200)
        ->and($spell->fresh()->status)->toBe(SizeScheduleStatus::Finished)
        ->and(restarts())->toBe(2);
    wasTold(Mail::CAME_DOWN);
});

test('the extra cost quoted is what the invoice adds', function (): void {
    ServerBillingPeriod::query()->update(['starts_at' => '2027-03-01 00:00:00']);
    $march = now()->toImmutable()->startOfMonth();
    $usual = app(ServerInvoiceService::class)->calculate($this->user, $march)['server_cost_pence'];
    $spell = planSpell();
    tick('2027-03-04 18:00:00');
    tick('2027-03-06 06:00:00');

    // Two days at £31 a month more, in a month of 31 days.
    expect($spell->extra_pence)->toBe(200)
        ->and(abs(app(ServerInvoiceService::class)->calculate($this->user, $march)['server_cost_pence'] - $usual - 200))->toBeLessThanOrEqual(1);
});

test('times are read in the customer\'s time zone, across a clock change', function (): void {
    // London is on UTC until 28 March 2027 at 01:00, then an hour ahead.
    $this->actingAs($this->user)->post(route('servers.size-schedules.store', $this->server), [
        'size' => 'cx43', 'starts_at' => '2027-03-27T18:00', 'ends_at' => '2027-03-29T06:00', 'timezone' => 'Europe/London',
    ])->assertSessionHasNoErrors()->assertRedirect(route('servers.size', $this->server) . '#busy-days');

    $spell = ServerSizeSchedule::sole();
    expect($spell->starts_at->toDateTimeString())->toBe('2027-03-27 18:00:00')
        ->and($spell->ends_at->toDateTimeString())->toBe('2027-03-29 05:00:00')
        ->and($spell->endsLabel())->toBe('Mon 29 Mar 2027, 06:00');

    $this->get(route('servers.size', $this->server))->assertOk()->assertSee('Mon 29 Mar 2027, 06:00')->assertSee('Europe/London');
    $this->get(route('servers.show', $this->server))->assertOk()->assertSee('up to cx43 on Sat 27 Mar 2027, 18:00');
});

test('times that make no sense are refused', function (string $starts, string $ends, string $field): void {
    $this->actingAs($this->user)->post(route('servers.size-schedules.store', $this->server), ['size' => 'cx43', 'starts_at' => $starts, 'ends_at' => $ends, 'timezone' => 'UTC'])
        ->assertSessionHasErrors($field);
    expect(ServerSizeSchedule::count())->toBe(0);
})->with([
    'already passed' => ['2027-02-28T10:00', '2027-03-02T10:00', 'starts_at'],
    'down before up' => ['2027-03-04T10:00', '2027-03-03T10:00', 'ends_at'],
    'too short' => ['2027-03-04T10:00', '2027-03-04T10:30', 'ends_at'],
    'too long' => ['2027-03-04T10:00', '2027-06-04T10:00', 'ends_at'],
    'not a time' => ['tomorrow', '2027-03-04T10:30', 'starts_at'],
]);

test('only bigger sizes and spells that don\'t overlap can be planned', function (): void {
    planSpell();
    $post = fn (array $data) => $this->actingAs($this->user)->post(route('servers.size-schedules.store', $this->server), ['timezone' => 'UTC', ...$data]);

    $post(['size' => 'cx23', 'starts_at' => '2027-04-01T10:00', 'ends_at' => '2027-04-02T10:00'])->assertSessionHasErrors('schedule');
    $post(['size' => 'cx53', 'starts_at' => '2027-03-06T06:30', 'ends_at' => '2027-03-07T10:00'])->assertSessionHasErrors('schedule');
    $post(['size' => 'cx53', 'starts_at' => '2027-03-06T07:00', 'ends_at' => '2027-03-07T10:00'])->assertSessionHasNoErrors();
    expect(ServerSizeSchedule::count())->toBe(2);
});

test('the form shows the extra cost before saving', function (): void {
    $quote = fn (string $ends) => $this->actingAs($this->user)->getJson(route('servers.size-schedules.quote', [$this->server, 'size' => 'cx43', 'starts_at' => '2027-03-04T18:00', 'ends_at' => $ends, 'timezone' => 'UTC']));

    $quote('2027-03-06T06:00')->assertOk()->assertJson(['ok' => true, 'message' => 'About £2.00 extra for 2 days at the bigger size.']);
    $quote('2027-03-04T22:00')->assertOk()->assertJson(['ok' => true, 'message' => 'No extra cost: it comes back down the same day (UTC).']);
    $quote('2027-03-04T18:10')->assertOk()->assertJson(['ok' => false]);
});

test('without a free server at the provider it waits online, says so once, and goes up when there is one', function (): void {
    $spell = planSpell();
    $this->available = false;
    tick('2027-03-04 18:00:00');
    tick('2027-03-04 18:05:00');

    expect(restarts())->toBe(0)->and($spell->fresh()->status)->toBe(SizeScheduleStatus::Scheduled)
        ->and($spell->fresh()->note)->toContain('no cx43 servers free');
    wasTold(Mail::DELAYED);

    $this->available = true;
    tick('2027-03-04 18:10:00');
    expect($spell->fresh()->status)->toBe(SizeScheduleStatus::Up);
});

test('the customer hears a day ahead when the size is sold out', function (): void {
    planSpell();
    $this->available = false;
    tick('2027-03-03 17:00:00');
    wasTold(Mail::MAY_NOT_GO_UP, 0);

    tick('2027-03-03 19:00:00');
    tick('2027-03-03 21:00:00');
    wasTold(Mail::MAY_NOT_GO_UP);
});

test('a spell that never got going ends as failed instead of going up late', function (): void {
    $spell = planSpell();
    $this->available = false;
    tick('2027-03-04 18:00:00');
    $this->available = true;
    tick('2027-03-06 06:00:01');

    expect($spell->fresh()->status)->toBe(SizeScheduleStatus::Failed)->and(restarts())->toBe(0);
    wasTold(Mail::NOT_UP);
});

test('a running job on the server holds the move, and a long one is reported', function (): void {
    $spell = planSpell();
    $environment = Environment::factory()->create(['server_id' => $this->server->id]);
    $action = Action::create(['site_id' => $environment->site_id, 'environment_id' => $environment->id, 'type' => 'backup', 'status' => 'running']);

    tick('2027-03-04 18:00:00');
    expect(restarts())->toBe(0);
    wasTold(Mail::DELAYED, 0);
    tick('2027-03-04 18:30:00');
    wasTold(Mail::DELAYED);

    $action->update(['status' => 'success']);
    tick('2027-03-04 18:31:00');
    expect($spell->fresh()->status)->toBe(SizeScheduleStatus::Up);
});

test('a refused move up is reported and not tried again', function (): void {
    $spell = planSpell();
    $this->changeTypeStatus = 422;
    tick('2027-03-04 18:00:00');
    tick('2027-03-04 18:10:00');

    expect($spell->fresh()->status)->toBe(SizeScheduleStatus::Failed)
        ->and($spell->fresh()->note)->toContain('no room')
        ->and($this->server->fresh()->provider_server_type)->toBe('cx33')
        ->and(restarts())->toBe(1);
    wasTold(Mail::NOT_UP);
});

test('a refused move down says the bigger size is still being paid for', function (): void {
    $spell = planSpell();
    tick('2027-03-04 18:00:00');
    $this->changeTypeStatus = 422;
    tick('2027-03-06 06:00:00');
    tick('2027-03-06 06:10:00');

    expect($spell->fresh()->status)->toBe(SizeScheduleStatus::StuckUp)
        ->and($this->server->fresh()->provider_server_type)->toBe('cx43')
        ->and(restarts())->toBe(2);
    wasTold(Mail::STUCK_UP);
});

test('a planned spell can be cancelled, brought down early or kept', function (): void {
    $this->actingAs($this->user);
    $cancelled = planSpell();
    $this->delete(route('servers.size-schedules.destroy', [$this->server, $cancelled]))->assertSessionHasNoErrors();
    tick('2027-03-04 18:00:00');
    expect($cancelled->fresh()->status)->toBe(SizeScheduleStatus::Cancelled)->and(restarts())->toBe(0);

    $early = planSpell('2027-03-05 18:00', '2027-03-08 06:00');
    tick('2027-03-05 18:00:00');
    $this->get(route('servers.size', $this->server))->assertOk()->assertSee('Bring it down now');
    $this->post(route('servers.size-schedules.come-down', [$this->server, $early]))->assertSessionHasNoErrors();
    tick('2027-03-05 20:00:00');
    expect($early->fresh()->status)->toBe(SizeScheduleStatus::Finished)->and($this->server->fresh()->provider_server_type)->toBe('cx33');

    $kept = planSpell('2027-03-10 18:00', '2027-03-11 18:00');
    tick('2027-03-10 18:00:00');
    $this->delete(route('servers.size-schedules.destroy', [$this->server, $kept]))->assertSessionHasNoErrors();
    tick('2027-03-11 18:00:00');
    expect($this->server->fresh()->provider_server_type)->toBe('cx43');
});

test('a size changed by hand during the spell is left alone', function (): void {
    $spell = planSpell();
    tick('2027-03-04 18:00:00');
    app(ServerResizeService::class)->request($this->server->fresh(), 'cx53');
    tick('2027-03-06 06:00:00');

    expect($spell->fresh()->status)->toBe(SizeScheduleStatus::Cancelled)->and($this->server->fresh()->provider_server_type)->toBe('cx53');
});

test('auto resize leaves a server alone during a planned spell', function (): void {
    $spell = planSpell();
    $spell->update(['status' => SizeScheduleStatus::Up]);
    $this->server->update(['autoscale_enabled' => true, 'autoscale_window_hour' => 9]);
    foreach (range(1, 30) as $i) {
        $this->server->usageSamples()->create(['recorded_at' => now()->subMinutes($i * 20), 'cpu_cores' => 4, 'load_1m' => 4, 'cpu_percent' => 99, 'memory_percent' => 99, 'disk_percent' => 15]);
    }

    expect(app(ServerResizeService::class)->autoscale())->toBe([]);
    $spell->update(['status' => SizeScheduleStatus::Finished]);
    expect(app(ServerResizeService::class)->autoscale())->toBe([$this->server->slug]);
});

test('a resize whose worker died stops showing as running', function (): void {
    Queue::fake();
    $spell = planSpell();
    tick('2027-03-04 18:00:00');
    expect($spell->fresh()->status)->toBe(SizeScheduleStatus::GoingUp);

    (new ResizeServerJob($this->server))->failed();
    tick('2027-03-04 19:00:00');

    expect($this->server->fresh()->isResizing())->toBeFalse()->and($spell->fresh()->status)->toBe(SizeScheduleStatus::Failed);
    wasTold(Mail::NOT_UP);
});

test('only the server\'s owner can plan or change a spell', function (): void {
    $spell = planSpell();
    $other = Server::factory()->create([...$this->server->only(['provider', 'provider_location', 'provider_server_type']), 'provider_server_id' => '5', 'user_id' => $this->user->id]);
    $this->actingAs($this->user)->delete(route('servers.size-schedules.destroy', [$other, $spell]))->assertNotFound();

    $this->actingAs(User::factory()->create());
    $this->post(route('servers.size-schedules.store', $this->server), [])->assertNotFound();
    $this->getJson(route('servers.size-schedules.quote', $this->server))->assertNotFound();
    $this->post(route('servers.size-schedules.come-down', [$this->server, $spell]))->assertNotFound();
    $this->delete(route('servers.size-schedules.destroy', [$this->server, $spell]))->assertNotFound();
    expect($spell->fresh()->status)->toBe(SizeScheduleStatus::Scheduled);
});

test('without a start time the server goes up straight away', function (): void {
    $this->actingAs($this->user)->post(route('servers.size-schedules.store', $this->server), ['size' => 'cx43', 'starts_at' => '', 'ends_at' => '2027-03-02T06:00', 'timezone' => 'UTC'])
        ->assertSessionHasNoErrors()->assertSessionHas('success', fn (string $message): bool => str_contains($message, 'within a minute or two'));

    tick('2027-03-01 09:01:00');
    expect($this->server->fresh()->provider_server_type)->toBe('cx43');
    tick('2027-03-02 06:00:00');
    expect($this->server->fresh()->provider_server_type)->toBe('cx33');
});

test('a server taken up by hand can be brought back down by hand', function (): void {
    $this->actingAs($this->user);
    $this->post(route('servers.resize', $this->server), ['server_type' => 'cx43'])->assertSessionHasNoErrors();
    expect($this->server->fresh()->provider_server_type)->toBe('cx43');

    $this->post(route('servers.resize', $this->server), ['server_type' => 'cx33'])->assertSessionHasNoErrors();
    expect($this->server->fresh()->provider_server_type)->toBe('cx33')->and($this->server->fresh()->monthly_price_pence)->toBe(2200);
    Http::assertNotSent(fn ($request): bool => ($request->data()['upgrade_disk'] ?? false) === true);
});
