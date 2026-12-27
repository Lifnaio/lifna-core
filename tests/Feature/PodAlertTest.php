<?php

use App\Models\Server;
use App\Models\Team;
use App\Models\User;
use App\Models\Workspace;
use App\Notifications\PodAlertNotification;
use App\Services\PodAlertService;
use Illuminate\Support\Facades\Notification;
use Spatie\Permission\Models\Role;

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $this->admin = User::factory()->create(['account_type' => 'admin']);
    $this->admin->assignRole('admin');
    config(['lifna.pod.alert_disk_percent' => 85, 'lifna.pod.alert_memory_percent' => 90]);
    Notification::fake();
});

function alertPod(array $attributes = []): Server
{
    return Server::factory()->create(array_merge([
        'name' => 'production-2', 'provider' => 'hetzner', 'status' => 'active', 'pod_public_key' => base64_encode(random_bytes(32)),
        'last_heartbeat_at' => now(),
        'capacity' => ['memory_bytes' => 100, 'memory_used_bytes' => 40, 'disk_bytes' => 100, 'disk_used_bytes' => 50],
    ], $attributes));
}

function memorySamples(Server $server, array $percents): void
{
    foreach ($percents as $i => $percent) {
        $server->usageSamples()->create([
            'recorded_at' => now()->subMinutes(5 * $i), 'cpu_cores' => 2, 'load_1m' => 0.5,
            'cpu_percent' => 25, 'memory_percent' => $percent, 'disk_percent' => 50,
        ]);
    }
}

test('a nearly full disk emails admins once and again when it recovers', function (): void {
    $server = alertPod(['capacity' => ['memory_bytes' => 100, 'memory_used_bytes' => 40, 'disk_bytes' => 100, 'disk_used_bytes' => 91]]);
    $alerts = app(PodAlertService::class);

    expect($alerts->check($server))->toBe(1);
    Notification::assertSentTo($this->admin, PodAlertNotification::class, fn (PodAlertNotification $n): bool => $n->kind === 'disk' && ! $n->resolved && str_contains((string) $n->detail, '91%'));

    expect($alerts->check($server->fresh()))->toBe(0)
        ->and($server->fresh()->alerts)->toHaveKey('disk');

    $server->update(['capacity' => ['memory_bytes' => 100, 'memory_used_bytes' => 40, 'disk_bytes' => 100, 'disk_used_bytes' => 60]]);
    expect($alerts->check($server->fresh()))->toBe(1);
    Notification::assertSentTo($this->admin, PodAlertNotification::class, fn (PodAlertNotification $n): bool => $n->kind === 'disk' && $n->resolved);
    expect($server->fresh()->alerts)->toBeNull();
});

test('memory alerts only fire when memory stays high, not on a brief spike', function (): void {
    $spike = alertPod(['name' => 'previews-1']);
    memorySamples($spike, [95, 60, 55]);
    $sustained = alertPod();
    memorySamples($sustained, [96, 93, 92]);

    $alerts = app(PodAlertService::class);
    expect($alerts->check($spike))->toBe(0)
        ->and($alerts->check($sustained))->toBe(1);
    Notification::assertSentTo($this->admin, PodAlertNotification::class, fn (PodAlertNotification $n): bool => $n->kind === 'memory' && $n->server->is($sustained) && str_contains((string) $n->detail, '92%'));
});

test('an offline pod alerts without raising or clearing its stale disk alert', function (): void {
    $server = alertPod(['status' => 'offline', 'last_heartbeat_at' => now()->subMinutes(20), 'alerts' => ['disk' => now()->toIso8601String()]]);

    expect(app(PodAlertService::class)->check($server))->toBe(1);
    Notification::assertSentTo($this->admin, PodAlertNotification::class, fn (PodAlertNotification $n): bool => $n->kind === 'offline' && ! $n->resolved);
    expect(array_keys($server->fresh()->alerts))->toEqualCanonicalizing(['offline', 'disk']);
});

test('a dedicated server\'s owner is told as well as admins', function (): void {
    $owner = User::factory()->create();
    $server = alertPod(['user_id' => $owner->id, 'status' => 'offline', 'last_heartbeat_at' => now()->subMinutes(20)]);

    app(PodAlertService::class)->check($server);

    Notification::assertSentTo([$this->admin, $owner], PodAlertNotification::class);
});

test('the scheduled check skips revoked and unenrolled servers', function (): void {
    alertPod(['status' => 'revoked', 'capacity' => ['disk_bytes' => 100, 'disk_used_bytes' => 99]]);
    alertPod(['status' => 'pending', 'pod_public_key' => null, 'capacity' => ['disk_bytes' => 100, 'disk_used_bytes' => 99]]);

    $this->artisan('lifna:check-pod-alerts')->expectsOutputToContain('Sent 0 Pod alert(s).')->assertSuccessful();
    Notification::assertNothingSent();
});

test('the alert email names the server and what to do', function (): void {
    $server = alertPod();
    $mail = (new PodAlertNotification($server, 'disk', 'Its disk is 91% full.'))->toMail($this->admin);

    expect($mail->subject)->toBe('[Lifna] production-2 is running out of disk space')
        ->and($mail->introLines[0])->toContain('91% full')
        ->and($mail->actionUrl)->toBe(route('admin.servers'));
});

test('a team server\'s owners and admins are told, not whoever added it or the rest of the team', function (): void {
    $team = Team::factory()->create();
    [$owner, $manager, $developer, $added] = User::factory()->count(4)->create();
    $team->members()->attach([$owner->id => ['role' => 'owner'], $manager->id => ['role' => 'admin'], $developer->id => ['role' => 'developer']]);
    $server = alertPod([
        'user_id' => $added->id, 'workspace_id' => Workspace::firstOrCreate(['team_id' => $team->id])->id,
        'status' => 'offline', 'last_heartbeat_at' => now()->subMinutes(20),
    ]);

    app(PodAlertService::class)->check($server);

    Notification::assertSentTo([$this->admin, $owner, $manager], PodAlertNotification::class);
    Notification::assertNotSentTo([$developer, $added], PodAlertNotification::class);
});

test('a server switched off for a resize is not reported as offline', function (): void {
    $server = alertPod(['status' => 'offline', 'last_heartbeat_at' => now()->subMinutes(6), 'resizing_to' => 'cx32', 'resize_started_at' => now()->subMinutes(6)]);
    $alerts = app(PodAlertService::class);
    expect($alerts->check($server))->toBe(0);

    $server->update(['resizing_to' => null, 'resize_started_at' => null, 'last_resized_at' => now()]);
    expect($alerts->check($server->fresh()))->toBe(0);
    Notification::assertNothingSent();

    $this->travel(PodAlertService::RESIZE_GRACE_MINUTES + 1)->minutes();
    expect($alerts->check($server->fresh()))->toBe(1);
    Notification::assertSentTo($this->admin, PodAlertNotification::class, fn (PodAlertNotification $n): bool => $n->kind === 'offline' && ! $n->resolved);
});

test('a server that stops checking in is emailed about once, and again when it is back', function (): void {
    $server = alertPod(['last_heartbeat_at' => now()->subMinutes(6)]);

    $this->artisan('lifna:mark-stale-pods')->assertSuccessful();
    $this->artisan('lifna:check-pod-alerts')->expectsOutputToContain('Sent 1 Pod alert(s).')->assertSuccessful();
    $this->artisan('lifna:check-pod-alerts')->expectsOutputToContain('Sent 0 Pod alert(s).')->assertSuccessful();

    $server->fresh()->update(['status' => 'active', 'last_heartbeat_at' => now()]);
    $this->artisan('lifna:check-pod-alerts')->expectsOutputToContain('Sent 1 Pod alert(s).')->assertSuccessful();
    Notification::assertSentToTimes($this->admin, PodAlertNotification::class, 2);
});
