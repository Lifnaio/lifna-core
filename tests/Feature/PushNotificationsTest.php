<?php

declare(strict_types=1);

use App\Enums\IncidentCategory;
use App\Enums\PushResult;
use App\Enums\TeamRole;
use App\Jobs\SendPushNotificationJob;
use App\Models\Agency;
use App\Models\Backup;
use App\Models\Deployment;
use App\Models\Environment;
use App\Models\NotificationSetting;
use App\Models\NotifiedIncident;
use App\Models\PushDevice;
use App\Models\Server;
use App\Models\Site;
use App\Models\SiteDomain;
use App\Models\Team;
use App\Models\User;
use App\Services\Notifications\AttentionService;
use App\Services\Notifications\Incident;
use App\Services\Notifications\IncidentFinder;
use App\Services\Notifications\IncidentMessage;
use App\Services\Notifications\PushDeviceService;
use App\Services\Notifications\WebPushSender;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Minishlink\WebPush\VAPID;

beforeEach(function (): void {
    $keys = VAPID::createVapidKeys();
    config(['lifna.push.public_key' => $keys['publicKey'], 'lifna.push.private_key' => $keys['privateKey'], 'lifna.push.subject' => 'https://cloud.example']);
});

/** A live site with a healthy production environment, a good deployment and a recent backup. */
function pushSite(User $user, array $site = [], array $production = []): Site
{
    $site = Site::factory()->create(['user_id' => $user->id, 'name' => 'Kestrel Ceramics', ...$site]);
    $env = Environment::factory()->create(['site_id' => $site->id, 'last_health_check_at' => now(), ...$production]);
    pushDeployment($env, 'success');
    pushBackup($env, 'complete');

    return $site->fresh();
}

function pushDeployment(Environment $env, string $status): Deployment
{
    return Deployment::create(['site_id' => $env->site_id, 'environment_id' => $env->id, 'branch' => 'main', 'status' => $status]);
}

function pushBackup(Environment $env, string $status, ?DateTimeInterface $at = null): Backup
{
    $backup = Backup::create(['site_id' => $env->site_id, 'environment_id' => $env->id, 'type' => 'automated', 'status' => $status]);
    $backup->forceFill(['created_at' => $at ?? now()])->save();

    return $backup;
}

function pushProduction(Site $site): Environment
{
    return Environment::query()->where('site_id', $site->id)->where('type', 'production')->firstOrFail();
}

/** @return list<string> */
function pushKeys(User $user): array
{
    return array_map(fn (Incident $incident): string => $incident->key, app(IncidentFinder::class)->for($user->fresh()));
}

/** @return array{endpoint: string, keys: array{p256dh: string, auth: string}} */
function pushSubscription(string $id = 'abc', string $host = 'fcm.googleapis.com'): array
{
    return ['endpoint' => "https://{$host}/send/{$id}", 'keys' => ['p256dh' => VAPID::createVapidKeys()['publicKey'], 'auth' => rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=')]];
}

function pushDevice(User $user, string $id = 'abc', array $attributes = []): PushDevice
{
    $subscription = pushSubscription($id);

    return PushDevice::create([
        'user_id' => $user->id, 'endpoint' => $subscription['endpoint'], 'endpoint_hash' => hash('sha256', $subscription['endpoint']),
        'public_key' => $subscription['keys']['p256dh'], 'auth_token' => $subscription['keys']['auth'], 'name' => 'Chrome on Mac', ...$attributes,
    ]);
}

/** @param  list<mixed>  $responses */
function fakePushService(array $responses, array &$sent = []): void
{
    $stack = HandlerStack::create(new MockHandler($responses));
    $stack->push(Middleware::history($sent));
    app()->instance(WebPushSender::class, new WebPushSender(['handler' => $stack]));
}

// --- What counts ---

test('nothing healthy or routine counts as an incident', function (): void {
    $user = User::factory()->create();
    $site = pushSite($user);
    // A sleeping preview, a failed preview deployment and a finished backup are all ordinary.
    $preview = Environment::factory()->create(['site_id' => $site->id, 'type' => 'preview', 'slug' => 'pr-1', 'status' => 'stopped', 'health_ok' => false, 'last_health_check_at' => now()]);
    pushDeployment($preview, 'failed');

    expect(pushKeys($user))->toBe([]);
});

test('each kind of problem is one incident that goes when it is fixed', function (Closure $break, Closure $fix, IncidentCategory $category): void {
    $user = User::factory()->create();
    $site = pushSite($user);

    $break($site);
    $found = app(IncidentFinder::class)->for($user->fresh());
    expect($found)->toHaveCount(1)->and($found[0]->category)->toBe($category);

    $fix($site);
    expect(pushKeys($user))->toBe([]);
})->with([
    'failed deployment' => [fn (Site $s): Deployment => pushDeployment(pushProduction($s), 'failed'), fn (Site $s): Deployment => pushDeployment(pushProduction($s), 'success'), IncidentCategory::Deployments],
    'site down' => [fn (Site $s) => pushProduction($s)->update(['health_ok' => false]), fn (Site $s) => pushProduction($s)->update(['health_ok' => true]), IncidentCategory::Availability],
    'failed backup' => [fn (Site $s): Backup => pushBackup(pushProduction($s), 'failed'), fn (Site $s): Backup => pushBackup(pushProduction($s), 'complete'), IncidentCategory::Backups],
    'overdue backup' => [fn (Site $s) => Backup::query()->update(['created_at' => now()->subHours(37)]), fn (Site $s): Backup => pushBackup(pushProduction($s), 'complete'), IncidentCategory::Backups],
    'certificate' => [
        fn (Site $s) => SiteDomain::factory()->create(['site_id' => $s->id, 'verified' => true, 'ssl_status' => 'failed']),
        fn (Site $s) => SiteDomain::query()->update(['ssl_status' => 'active']), IncidentCategory::Certificates,
    ],
    'storage' => [fn (Site $s) => $s->forceFill(['storage_alert_level' => 100])->save(), fn (Site $s) => $s->forceFill(['storage_alert_level' => 80])->save(), IncidentCategory::Limits],
    'setup' => [fn (Site $s) => $s->update(['status' => 'failed']), fn (Site $s) => $s->update(['status' => 'active']), IncidentCategory::Deployments],
    'billing' => [fn (Site $s) => $s->update(['billing_status' => 'past_due']), fn (Site $s) => $s->update(['billing_status' => 'active']), IncidentCategory::Billing],
]);

test('the newest backup is the one made last, not the one recorded last', function (): void {
    $user = User::factory()->create();
    $site = pushSite($user);
    pushBackup(pushProduction($site), 'failed', now()->subDays(3));

    expect(pushKeys($user))->toBe([]);
});

test('a stale health check says nothing about now', function (): void {
    $user = User::factory()->create();
    pushSite($user, production: ['health_ok' => false, 'last_health_check_at' => now()->subHours(2)]);

    expect(pushKeys($user))->toBe([]);
});

test('a failed deployment that takes the site down is one incident', function (): void {
    $user = User::factory()->create();
    $site = pushSite($user, production: ['health_ok' => false]);
    $deployment = pushDeployment(pushProduction($site), 'failed');
    SiteDomain::factory()->create(['site_id' => $site->id, 'verified' => true, 'ssl_status' => 'failed']);

    expect(pushKeys($user))->toBe(["deployment:{$deployment->id}"]);
});

test('an offline server is one incident however many of its sites are down', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->dedicatedFor($user)->create(['status' => 'offline']);
    foreach (range(1, 3) as $n) {
        pushSite($user, production: ['server_id' => $server->id, 'health_ok' => false, 'slug' => "main-{$n}"]);
    }

    expect(pushKeys($user))->toBe(["server:{$server->id}:offline"]);

    // Someone who shares the site but not the server is told about the site, because nobody told them about the server.
    $team = Team::factory()->create();
    $member = User::factory()->create();
    $team->members()->attach($member, ['role' => TeamRole::Developer->value]);
    $shared = Site::query()->firstOrFail();
    $shared->update(['team_id' => $team->id]);
    expect(pushKeys($member))->toBe(['down:' . pushProduction($shared)->id]);
});

test('a server short of disk counts until the alert clears', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->dedicatedFor($user)->create(['alerts' => ['disk' => now()->toIso8601String()]]);
    expect(pushKeys($user))->toBe(["server:{$server->id}:resources"]);

    $server->update(['alerts' => []]);
    expect(pushKeys($user))->toBe([]);
});

// --- Who it counts for ---

test('people only see incidents on sites they can change', function (): void {
    $owner = User::factory()->create();
    $people = collect(TeamRole::cases())->mapWithKeys(fn (TeamRole $role): array => [$role->value => User::factory()->create()]);
    $team = Team::factory()->create();
    foreach ($people as $role => $person) {
        $team->members()->attach($person, ['role' => $role]);
    }
    $site = pushSite($owner, ['team_id' => $team->id]);
    pushDeployment(pushProduction($site), 'failed');
    $stranger = User::factory()->create();
    $admin = User::factory()->create(['account_type' => 'admin']);

    foreach ($people as $role => $person) {
        expect(count(pushKeys($person)))->toBe(TeamRole::from($role)->canChangeSites() ? 1 : 0, $role)
            ->and($person->can('update', $site))->toBe(TeamRole::from($role)->canChangeSites());
    }
    expect(pushKeys($stranger))->toBe([])
        ->and(pushKeys($admin))->toBe([], 'administrators are not told about every customer site')
        // Moving a site into a team they are not in takes it out of the owner's hands too.
        ->and(pushKeys($owner))->toBe([]);
});

test('agency owners and managers see client sites and nobody else does', function (): void {
    $owner = User::factory()->create();
    $agency = Agency::factory()->create(['owner_id' => $owner->id]);
    $member = User::factory()->create();
    $agency->members()->attach($member, ['role' => 'member']);
    $site = pushSite(User::factory()->create(), ['agency_id' => $agency->id, 'team_id' => null]);
    pushDeployment(pushProduction($site), 'failed');

    expect(pushKeys($owner))->toHaveCount(1)->and(pushKeys($member))->toBe([]);
});

test('losing access takes the incident out of the count at once', function (): void {
    $team = Team::factory()->create();
    $member = User::factory()->create();
    $team->members()->attach($member, ['role' => TeamRole::Admin->value]);
    pushDeployment(pushProduction(pushSite(User::factory()->create(), ['team_id' => $team->id])), 'failed');

    $service = app(AttentionService::class);
    expect($service->current($member)->badge()['count'])->toBe(1);
    $team->members()->detach($member);
    expect($service->current($member)->badge()['count'])->toBe(0);
});

test('a blocked person has no incidents', function (): void {
    $user = User::factory()->create();
    pushDeployment(pushProduction(pushSite($user)), 'failed');
    $user->forceFill(['blocked_at' => now()])->save();

    expect(pushKeys($user))->toBe([]);
});

// --- The count ---

test('the version rises only when the count changes', function (): void {
    $user = User::factory()->create();
    $site = pushSite($user);
    $service = app(AttentionService::class);

    $empty = $service->current($user)->badge();
    expect($empty['count'])->toBe(0)->and($empty['version'])->toBeGreaterThan(0)
        ->and($service->current($user)->badge())->toBe($empty);

    pushDeployment(pushProduction($site), 'failed');
    $one = $service->current($user)->badge();
    expect($one['count'])->toBe(1)->and($one['version'])->toBeGreaterThan($empty['version'])->and($one['stream'])->toBe($empty['stream']);

    // A database restored from a backup starts from an older version, and still ends up ahead.
    NotificationSetting::query()->update(['badge_version' => 1, 'badge_count' => 5]);
    expect($service->current($user)->badge()['version'])->toBeGreaterThanOrEqual($one['version']);

    // Two changes in the same millisecond still get different versions.
    $this->travelTo(now()->startOfSecond());
    NotificationSetting::query()->update(['badge_version' => now()->getTimestampMs(), 'badge_count' => 9]);
    expect($service->current($user)->badge()['version'])->toBe(now()->getTimestampMs() + 1);
});

test('every device gets the same count, and it clears when the problem is fixed', function (): void {
    $user = User::factory()->create();
    $site = pushSite($user);
    pushDeployment(pushProduction($site), 'failed');
    [$phone, $laptop] = [pushDevice($user, 'phone'), pushDevice($user, 'laptop')];
    $state = fn (PushDevice $device) => $this->actingAs($user)->withCookie(PushDeviceService::COOKIE, (string) $device->id)->withCredentials()->getJson(route('notifications.state'))->assertOk()->json();

    expect($state($phone)['badge'])->toBe($state($laptop)['badge'])->and($state($phone)['badge']['count'])->toBe(1)
        ->and($state($phone)['device'])->toBe(['expired' => false, 'endpoint' => $phone->endpoint_hash]);

    pushDeployment(pushProduction($site), 'success');
    expect($state($laptop)['badge']['count'])->toBe(0)->and($state($phone)['badge']['count'])->toBe(0);
});

test('the state is private and needs a signed-in person', function (): void {
    $this->getJson(route('notifications.state'))->assertUnauthorized();
    $response = $this->actingAs(User::factory()->create())->getJson(route('notifications.state'))->assertOk();
    expect($response->headers->get('Cache-Control'))->toContain('no-store')->and($response->json('device'))->toBeNull();
});

// --- When people are told ---

test('a new incident is pushed once to every device', function (): void {
    Queue::fake();
    $user = User::factory()->create();
    $site = pushSite($user);
    pushDevice($user, 'phone');
    pushDevice($user, 'laptop');
    pushDevice($user, 'paused', ['paused_at' => now()]);
    pushDevice($user, 'gone', ['expired_at' => now()]);
    $deployment = pushDeployment(pushProduction($site), 'failed');

    $this->artisan('lifna:notify-incidents')->assertSuccessful();
    $this->artisan('lifna:notify-incidents')->assertSuccessful();
    Queue::assertPushed(SendPushNotificationJob::class, 2);

    // A second failure is new news.
    $second = pushDeployment(pushProduction($site), 'failed');
    $this->artisan('lifna:notify-incidents')->assertSuccessful();
    Queue::assertPushed(SendPushNotificationJob::class, 4);
    Queue::assertPushed(SendPushNotificationJob::class, fn ($job): bool => $job->incidentKeys === ["deployment:{$second->id}"]);
    expect($deployment->id)->not->toBe($second->id);
});

test('a site has to stay down for two checks, and a flapping one is not announced again', function (): void {
    Queue::fake();
    $user = User::factory()->create();
    $production = pushProduction(pushSite($user, production: ['health_ok' => false]));
    pushDevice($user);
    $run = function (bool $ok = false) use ($production, $user): int {
        $production->update(['health_ok' => $ok, 'last_health_check_at' => now()]);

        return app(AttentionService::class)->notify($user);
    };

    expect($run())->toBe(0);
    // The count doesn't wait: it is only the interruption that does.
    expect(app(AttentionService::class)->current($user)->badge()['count'])->toBe(1);
    $this->travel(7)->minutes();
    expect($run())->toBe(1);

    $run(ok: true);
    $this->travel(10)->minutes();
    expect($run())->toBe(0);

    // Gone for good, then back another day.
    $run(ok: true);
    $this->travel(2)->hours();
    $run(ok: true);
    $this->travel(1)->hours();
    expect($run())->toBe(0);
    $this->travel(7)->minutes();
    expect($run())->toBe(1);
});

test('turning notifications on does not replay old problems', function (): void {
    Queue::fake();
    $user = User::factory()->create();
    $site = pushSite($user);
    pushDeployment(pushProduction($site), 'failed');

    $this->actingAs($user)->postJson(route('notifications.device.store'), pushSubscription())->assertCreated();
    $this->artisan('lifna:notify-incidents');
    Queue::assertNothingPushed();

    pushBackup(pushProduction($site), 'failed');
    $this->artisan('lifna:notify-incidents');
    Queue::assertPushed(SendPushNotificationJob::class, 1);
});

test('one person failing does not stop the next', function (): void {
    Queue::fake();
    [$first, $second] = [User::factory()->create(), User::factory()->create()];
    pushDevice($first, 'one');
    pushDevice($second, 'two');
    pushDeployment(pushProduction(pushSite($second)), 'failed');
    $finder = Mockery::mock(IncidentFinder::class)->makePartial();
    $finder->shouldReceive('for')->andReturnUsing(fn (User $user): array => $user->is($first) ? throw new RuntimeException('Broken') : (new IncidentFinder)->for($user));
    app()->instance(IncidentFinder::class, $finder);

    $this->artisan('lifna:notify-incidents')->assertSuccessful();
    Queue::assertPushed(SendPushNotificationJob::class, 1);
});

test('nothing is sent and old devices are still tidied when push is not set up', function (): void {
    Queue::fake();
    config(['lifna.push.private_key' => null]);
    $user = User::factory()->create();
    pushDeployment(pushProduction(pushSite($user)), 'failed');
    pushDevice($user, 'live');
    pushDevice($user, 'old', ['expired_at' => now()->subDays(31)]);
    pushDevice($user, 'recent', ['expired_at' => now()->subDays(29)]);

    $this->artisan('lifna:notify-incidents')->assertSuccessful();
    Queue::assertNothingPushed();
    expect(PushDevice::count())->toBe(2);
});

// --- What a push says ---

test('a push names the team but not the site unless asked to', function (): void {
    $user = User::factory()->create();
    $team = Team::factory()->create(['name' => 'Meridian Studio']);
    $team->members()->attach($user, ['role' => TeamRole::Developer->value]);
    $site = pushSite(User::factory()->create(), ['team_id' => $team->id]);
    $deployment = pushDeployment(pushProduction($site), 'failed');
    $message = function () use ($user): array {
        $attention = app(AttentionService::class)->current($user);

        return IncidentMessage::for($attention, $attention->incidents);
    };

    expect($message())->toMatchArray([
        'title' => 'Production deployment failed',
        'body' => 'A site in Meridian Studio: the last deployment did not finish.',
        'tag' => "deployment-{$deployment->id}",
        'url' => "/sites/{$site->slug}/deployments/{$deployment->id}",
    ])->and($message()['badge']['count'])->toBe(1);

    NotificationSetting::query()->update(['show_names' => true]);
    expect($message()['body'])->toStartWith('Kestrel Ceramics: ');
});

test('several incidents at once arrive as one push', function (): void {
    $user = User::factory()->create();
    $site = pushSite($user);
    pushDeployment(pushProduction($site), 'failed');
    pushBackup(pushProduction($site), 'failed');
    $attention = app(AttentionService::class)->current($user);

    expect(IncidentMessage::for($attention, $attention->incidents))->toMatchArray([
        'title' => '2 things need your attention', 'body' => 'Production deployment failed, Backup failed.', 'url' => '/account?tab=notifications',
    ]);
});

test('every incident opens a page its reader may see', function (): void {
    $user = User::factory()->create();
    $server = Server::factory()->dedicatedFor($user)->create(['alerts' => ['memory' => now()->toIso8601String()]]);
    $failed = pushSite($user);
    pushDeployment(pushProduction($failed), 'failed');
    pushBackup(pushProduction($failed), 'failed');
    $failed->forceFill(['storage_alert_level' => 100, 'billing_status' => 'past_due'])->save();
    pushSite($user, production: ['health_ok' => false]);
    pushSite($user, ['status' => 'failed']);
    SiteDomain::factory()->create(['site_id' => pushSite($user)->id, 'verified' => true, 'ssl_status' => 'failed']);

    $incidents = app(IncidentFinder::class)->for($user->fresh());
    expect(count(array_unique(array_map(fn (Incident $incident): string => $incident->key, $incidents))))->toBe(8)->and($server->name)->not->toBe('');
    foreach ($incidents as $incident) {
        expect($incident->url)->toStartWith('/');
        $this->actingAs($user)->get($incident->url)->assertOk();
    }
    $stranger = User::factory()->create();
    $this->actingAs($stranger)->get("/sites/{$failed->slug}")->assertForbidden();
});

test('a link opened while signed out is reached after signing in', function (): void {
    $user = User::factory()->create();
    $site = pushSite($user);
    $this->get("/sites/{$site->slug}/backups")->assertRedirect(route('login'));
    expect(session('url.intended'))->toEndWith("/sites/{$site->slug}/backups");
});

// --- Delivery ---

test('a push is encrypted, signed and never follows a redirect', function (): void {
    $sent = [];
    fakePushService([new Response(201), new Response(302, ['Location' => 'http://169.254.169.254/'])], $sent);
    $user = User::factory()->create();
    $device = pushDevice($user);
    $message = ['title' => 'Site not responding', 'body' => 'Kestrel', 'tag' => 'down-1', 'url' => '/sites', 'badge' => ['stream' => 'x', 'version' => 1, 'count' => 1]];

    expect(app(WebPushSender::class)->send($device, $message, 'high'))->toBe(PushResult::Delivered)
        ->and(app(WebPushSender::class)->send($device, $message))->toBe(PushResult::Rejected)
        ->and($sent)->toHaveCount(2);
    $request = $sent[0]['request'];
    expect($request->getHeaderLine('Authorization'))->toStartWith('vapid t=')
        ->and($request->getHeaderLine('Urgency'))->toBe('high')
        ->and($request->getHeaderLine('Content-Encoding'))->toBe('aes128gcm')
        ->and((string) $request->getBody())->not->toContain('Kestrel');
});

test('what the push service answers decides what happens to the device', function (mixed $response, PushResult $expected): void {
    fakePushService([$response]);
    expect(app(WebPushSender::class)->send(pushDevice(User::factory()->create()), ['title' => 'T', 'body' => 'B', 'tag' => 't', 'url' => '/', 'badge' => ['stream' => 'x', 'version' => 1, 'count' => 0]]))->toBe($expected);
})->with([
    'gone' => [fn (): Response => new Response(410), PushResult::Expired],
    'not found' => [fn (): Response => new Response(404), PushResult::Expired],
    'busy' => [fn (): Response => new Response(429), PushResult::Retry],
    'broken' => [fn (): Response => new Response(503), PushResult::Retry],
    'unreachable' => [fn (): ConnectException => new ConnectException('No route', new PsrRequest('POST', 'https://fcm.googleapis.com')), PushResult::Retry],
    'refused' => [fn (): Response => new Response(403), PushResult::Rejected],
]);

test('a delivery that fails is tried again with the count as it is then', function (): void {
    $sent = [];
    fakePushService([new Response(503), new Response(201)], $sent);
    $user = User::factory()->create();
    $site = pushSite($user);
    $deployment = pushDeployment(pushProduction($site), 'failed');
    $device = pushDevice($user);
    $job = new SendPushNotificationJob($device->id, ["deployment:{$deployment->id}"]);

    expect(fn () => app()->call($job->handle(...)))->toThrow(App\Exceptions\PushDeliveryFailed::class);
    expect($device->fresh()->isReachable())->toBeTrue()->and($job->tries)->toBe(5)->and($job->backoff)->toHaveCount(4);
    app()->call($job->handle(...));
    expect($sent)->toHaveCount(2)->and($device->fresh()->last_used_at)->not->toBeNull();
});

test('a push that no longer applies is dropped', function (Closure $change): void {
    $sent = [];
    fakePushService([], $sent);
    $user = User::factory()->create();
    $site = pushSite($user);
    $deployment = pushDeployment(pushProduction($site), 'failed');
    $device = pushDevice($user);
    $change($user, $site, $device);

    app()->call([new SendPushNotificationJob($device->id, ["deployment:{$deployment->id}"]), 'handle']);
    expect($sent)->toBe([]);
})->with([
    'fixed since' => [fn (User $u, Site $s): Deployment => pushDeployment(pushProduction($s), 'success')],
    'access lost' => [fn (User $u, Site $s) => $s->update(['user_id' => User::factory()->create()->id])],
    'signed out' => [fn (User $u, Site $s, PushDevice $d) => $d->update(['paused_at' => now()])],
    'device removed' => [fn (User $u, Site $s, PushDevice $d) => $d->delete()],
    'person blocked' => [fn (User $u) => $u->forceFill(['blocked_at' => now()])->save()],
    'kind switched off' => [fn (User $u) => NotificationSetting::forUser($u)->update(['muted_categories' => ['deployments']])],
]);

test('an expired subscription is marked and not sent to again', function (): void {
    $sent = [];
    fakePushService([new Response(410)], $sent);
    $user = User::factory()->create();
    $deployment = pushDeployment(pushProduction(pushSite($user)), 'failed');
    $device = pushDevice($user);
    $job = new SendPushNotificationJob($device->id, ["deployment:{$deployment->id}"]);

    app()->call($job->handle(...));
    app()->call($job->handle(...));
    expect($sent)->toHaveCount(1)->and($device->fresh()->expired_at)->not->toBeNull();
});

// --- Devices ---

test('a browser registers, and its address is encrypted', function (): void {
    $user = User::factory()->create();
    $subscription = pushSubscription();
    $this->actingAs($user)->withHeader('User-Agent', 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Safari/605.1.15')
        ->postJson(route('notifications.device.store'), [...$subscription, 'touch' => true])
        ->assertCreated()->assertJson(['name' => 'Safari on iPad'])->assertCookie(PushDeviceService::COOKIE);

    $row = (array) DB::table('push_devices')->first();
    expect($row['user_id'])->toBe($user->id)
        ->and($row['endpoint'])->not->toContain('googleapis')
        ->and($row['auth_token'])->not->toBe($subscription['keys']['auth'])
        ->and(PushDevice::first()->endpoint)->toBe($subscription['endpoint'])
        ->and(PushDevice::first()->toArray())->not->toHaveKeys(['endpoint', 'public_key', 'auth_token']);
});

test('only known push services are accepted', function (string $endpoint): void {
    $this->actingAs(User::factory()->create())->postJson(route('notifications.device.store'), ['endpoint' => $endpoint, 'keys' => pushSubscription()['keys']])
        ->assertUnprocessable()->assertJsonValidationErrors('endpoint');
    expect(PushDevice::count())->toBe(0);
})->with([
    'http://fcm.googleapis.com/x', 'https://169.254.169.254/latest', 'https://fcm.googleapis.com.evil.example/x', 'https://evil.example/?fcm.googleapis.com',
    'https://user@fcm.googleapis.com/x', 'https://fcm.googleapis.com:8443/x', 'https://push.apple.com.evil.example/x', 'https://evilpush.apple.com.example', 'not a url',
]);

test('the known push services are all accepted', function (string $host): void {
    expect(WebPushSender::accepts("https://{$host}/x"))->toBeTrue();
})->with(['fcm.googleapis.com', 'web.push.apple.com', 'wns2-par02p.notify.windows.com', 'updates.push.services.mozilla.com']);

test('registering needs push to be set up', function (): void {
    config(['lifna.push.public_key' => null]);
    $this->actingAs(User::factory()->create())->postJson(route('notifications.device.store'), pushSubscription())->assertStatus(503);
});

test('a browser belongs to whoever last turned notifications on in it', function (): void {
    [$first, $second] = [User::factory()->create(), User::factory()->create()];
    $subscription = pushSubscription();
    $this->actingAs($first)->postJson(route('notifications.device.store'), $subscription)->assertCreated();
    $this->actingAs($second)->postJson(route('notifications.device.store'), $subscription)->assertCreated();

    expect(PushDevice::count())->toBe(1)->and(PushDevice::first()->user_id)->toBe($second->id);
});

test('a browser with a new address replaces its old one', function (): void {
    $user = User::factory()->create();
    $old = pushDevice($user, 'old');
    $this->actingAs($user)->withCookie(PushDeviceService::COOKIE, (string) $old->id)->withCredentials()->postJson(route('notifications.device.store'), pushSubscription('new'))->assertCreated();

    expect(PushDevice::count())->toBe(1)->and(PushDevice::first()->endpoint)->toEndWith('/new');
});

test('nobody can see or remove another person\'s device', function (): void {
    $device = pushDevice(User::factory()->create());
    $this->actingAs(User::factory()->create())->withCookie(PushDeviceService::COOKIE, (string) $device->id)->withCredentials();

    $this->getJson(route('notifications.state'))->assertJson(['device' => null]);
    $this->deleteJson(route('notifications.device.destroy'))->assertOk();
    $this->delete(route('notifications.devices.remove', $device))->assertNotFound();
    $this->postJson(route('notifications.test'))->assertConflict();
    expect($device->fresh())->not->toBeNull();
});

test('turning off removes this device, and any other can be removed from the list', function (): void {
    $user = User::factory()->create();
    [$here, $there] = [pushDevice($user, 'here'), pushDevice($user, 'there')];
    $this->actingAs($user)->withCookie(PushDeviceService::COOKIE, (string) $here->id)->withCredentials()->deleteJson(route('notifications.device.destroy'))->assertOk();
    expect(PushDevice::pluck('id')->all())->toBe([$there->id]);
    $this->delete(route('notifications.devices.remove', $there))->assertRedirect(route('account.show', ['tab' => 'notifications']));
    expect(PushDevice::count())->toBe(0);
});

test('signing out pauses this device and signing in as the same person resumes it', function (): void {
    Queue::fake();
    $user = User::factory()->create();
    [$here, $other] = [pushDevice($user, 'here'), pushDevice($user, 'other')];
    $this->withCookie(PushDeviceService::COOKIE, (string) $here->id);

    $this->actingAs($user)->post(route('logout'));
    expect($here->fresh()->paused_at)->not->toBeNull()->and($other->fresh()->paused_at)->toBeNull();

    $login = fn (User $as) => event(new Illuminate\Auth\Events\Login('web', $as, false));
    request()->cookies->set(PushDeviceService::COOKIE, (string) $here->id);
    $login(User::factory()->create());
    expect($here->fresh()->paused_at)->not->toBeNull();
    $login($user);
    expect($here->fresh()->paused_at)->toBeNull();
});

test('a new password removes other devices, and blocking or deleting an account removes them all', function (): void {
    $user = User::factory()->create();
    [$here, $other] = [pushDevice($user, 'here'), pushDevice($user, 'other')];
    request()->cookies->set(PushDeviceService::COOKIE, (string) $here->id);
    $user->update(['name' => 'Someone Else']);
    expect(PushDevice::count())->toBe(2);

    $user->forceFill(['password' => bcrypt('a-new-Password-1!')])->save();
    expect(PushDevice::pluck('id')->all())->toBe([$here->id])->and($other->fresh())->toBeNull();

    $user->forceFill(['blocked_at' => now()])->save();
    expect(PushDevice::count())->toBe(0);

    $leaving = User::factory()->create();
    pushDevice($leaving, 'leaving');
    $this->actingAs($leaving)->post(route('account.delete'), ['confirm' => 'DELETE MY ACCOUNT']);
    expect(PushDevice::count())->toBe(0);
});

test('a test goes to this device and reports what the push service said', function (int $status, int $expected, bool $expires): void {
    fakePushService([new Response($status)]);
    $user = User::factory()->create();
    $device = pushDevice($user);
    $this->actingAs($user)->withCookie(PushDeviceService::COOKIE, (string) $device->id)->withCredentials()->postJson(route('notifications.test'))->assertStatus($expected)->assertJsonStructure(['message']);
    expect($device->fresh()->expired_at !== null)->toBe($expires);
})->with([[201, 200, false], [410, 410, true], [500, 502, false]]);

test('an open app checking its count does not use up the limit on tests', function (): void {
    fakePushService([new Response(201)]);
    $user = User::factory()->create();
    $device = pushDevice($user);
    $this->actingAs($user)->withCookie(PushDeviceService::COOKIE, (string) $device->id)->withCredentials();
    foreach (range(1, 10) as $_) {
        $this->getJson(route('notifications.state'))->assertOk();
    }

    $this->postJson(route('notifications.test'))->assertOk();
});

// --- Preferences ---

test('preferences change the count and what is sent', function (): void {
    $user = User::factory()->create();
    $team = Team::factory()->create(['name' => 'Meridian Studio']);
    $team->members()->attach($user, ['role' => TeamRole::Admin->value]);
    pushBackup(pushProduction(pushSite($user)), 'failed');
    pushDeployment(pushProduction(pushSite(User::factory()->create(), ['team_id' => $team->id])), 'failed');
    $count = fn (): int => app(AttentionService::class)->current($user)->badge()['count'];
    $all = collect(IncidentCategory::cases())->mapWithKeys(fn ($category): array => [$category->value => '1'])->all();
    $groups = ['personal' => '1', "team-{$team->id}" => '1'];
    $save = fn (array $data) => $this->actingAs($user)->patch(route('notifications.update'), $data)->assertSessionHasNoErrors()->assertRedirect();

    expect($count())->toBe(2);
    $save(['badge_enabled' => '1', 'categories' => array_diff_key($all, ['backups' => 1]), 'groups' => $groups]);
    expect($count())->toBe(1);
    $save(['badge_enabled' => '1', 'categories' => $all, 'groups' => ['personal' => '1']]);
    expect($count())->toBe(1);
    // Off sends zero, so an icon that already shows a number clears.
    $before = NotificationSetting::first()->badge_version;
    $save(['categories' => $all, 'groups' => $groups]);
    expect($count())->toBe(0)->and(NotificationSetting::first()->badge_version)->toBeGreaterThan($before);
});

test('switching a kind back on does not announce old news', function (): void {
    Queue::fake();
    $user = User::factory()->create();
    pushDevice($user);
    pushBackup(pushProduction(pushSite($user)), 'failed');
    NotificationSetting::forUser($user)->update(['muted_categories' => ['backups']]);
    $this->artisan('lifna:notify-incidents');
    $this->actingAs($user)->patch(route('notifications.update'), ['badge_enabled' => '1', 'categories' => ['backups' => '1']]);
    $this->artisan('lifna:notify-incidents');

    Queue::assertNothingPushed();
    expect(NotifiedIncident::count())->toBe(1)->and(app(AttentionService::class)->current($user)->badge()['count'])->toBe(1);
});

test('preferences refuse other people\'s teams and made-up kinds', function (): void {
    $team = Team::factory()->create();
    $this->actingAs(User::factory()->create())
        ->patch(route('notifications.update'), ['groups' => ["team-{$team->id}" => '1'], 'categories' => ['nonsense' => '1']])
        ->assertSessionHasErrors(['groups', 'categories']);
});

// --- Pages ---

test('the settings page shows what applies', function (): void {
    $user = User::factory()->create();
    pushDeployment(pushProduction(pushSite($user)), 'failed');
    $device = pushDevice($user);
    $page = $this->actingAs($user)->withCookie(PushDeviceService::COOKIE, (string) $device->id)->get(route('account.show', ['tab' => 'notifications']))->assertOk();
    $page->assertSee('data-lifna-push', false)->assertSee('Production deployment failed')->assertSee('Kestrel Ceramics')->assertSee('This device')
        ->assertDontSee($device->endpoint)->assertDontSee((string) config('lifna.push.private_key'));
    foreach (IncidentCategory::cases() as $category) {
        $page->assertSee($category->label());
    }
    // One place for incidents to come from is no choice.
    $page->assertDontSee('groups[personal]', false);

    config(['lifna.push.public_key' => null]);
    $this->get(route('account.show', ['tab' => 'notifications']))->assertOk()->assertDontSee('data-lifna-push', false)->assertSee('not set up on this Lifna installation');
});

test('the manifest and worker are served without a session', function (): void {
    $manifest = $this->get('/manifest.webmanifest')->assertOk()->assertHeader('Content-Type', 'application/manifest+json');
    expect($manifest->headers->getCookies())->toBe([])->and($manifest->json())->toMatchArray(['id' => '/lifna-cloud', 'name' => 'Lifna Cloud', 'display' => 'standalone', 'scope' => '/']);
    foreach ($manifest->json('icons') as $icon) {
        $size = (int) $icon['sizes'];
        expect(getimagesize(public_path($icon['src'])))->toMatchArray([0 => $size, 1 => $size]);
    }

    $worker = $this->get('/service-worker.js')->assertOk();
    expect($worker->headers->get('Content-Type'))->toContain('javascript')->and($worker->headers->getCookies())->toBe([])
        ->and($worker->getContent())->toContain('Lifna Cloud')->toContain('showNotification');
});

test('pages carry the manifest, and signed-out ones clear the icon', function (): void {
    $this->get(route('login'))->assertOk()->assertSee('/manifest.webmanifest', false)->assertSee('data-lifna-notifications', false)->assertDontSee(route('notifications.state', absolute: false), false);
    $page = $this->actingAs(User::factory()->create())->get(route('account.show'))->assertSee(json_encode(route('notifications.state', absolute: false), JSON_UNESCAPED_SLASHES), false);
    expect($page->headers->get('Content-Security-Policy'))->toContain("worker-src 'self'")->toContain("manifest-src 'self'");
});

test('the key command prints a pair and saves nothing', function (): void {
    $this->artisan('lifna:push-keys')->expectsOutputToContain('VAPID_PUBLIC_KEY=')->expectsOutputToContain('VAPID_PRIVATE_KEY=')->assertSuccessful();
});
