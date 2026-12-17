<?php

use App\Jobs\ReenrolPodOverSshJob;
use App\Models\PodEnrolmentToken;
use App\Models\Server;
use App\Models\User;
use App\Services\Infrastructure\PodSshReenrolment;
use App\Services\Infrastructure\SshRunner;
use App\Services\PodJobSigner;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Role;

class FakeSshRunner implements SshRunner
{
    /** @var list<array{host: string, key: string, command: string, expected_host_key: ?string}> */
    public array $calls = [];

    public function __construct(public int $exit = 0, public string $output = 'Done.', public ?Throwable $throw = null, public string $hostKey = 'SHA256:test') {}

    public function run(string $host, string $privateKey, string $command, int $timeoutSeconds, ?string $expectedHostKey = null): array
    {
        $this->calls[] = ['host' => $host, 'key' => $privateKey, 'command' => $command, 'expected_host_key' => $expectedHostKey];
        if ($this->throw instanceof Throwable) {
            throw $this->throw;
        }
        if ($expectedHostKey !== null && $expectedHostKey !== $this->hostKey) {
            throw new App\Services\Infrastructure\ServerProviderException("{$host} answered with SSH host key {$this->hostKey}, not the {$expectedHostKey} Lifna saw before, so Lifna did not log in.");
        }

        return ['exit' => $this->exit, 'output' => $this->output, 'host_key' => $this->hostKey];
    }
}

beforeEach(function (): void {
    Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web']);
    $this->admin = User::factory()->create(['account_type' => 'admin']);
    $this->admin->assignRole('admin');
    config([
        'lifna.pod.enabled' => true,
        'lifna.pod.core_url' => 'https://app.lifna.test',
        'lifna.pod.agent_version' => 'v0.3.0',
        'lifna.pod.agent_release_url' => '',
        'lifna.pod.job_signing_key' => PodJobSigner::generateKeyPair()['secret'],
    ]);
    Cache::flush();
    Http::fake(['*' => Http::response('', 404)]);
});

function sshPod(array $attributes = []): Server
{
    return Server::factory()->create(array_merge([
        'name' => 'previews-1', 'provider' => 'hetzner', 'status' => 'active', 'provider_server_id' => '42',
        'public_ipv4' => '203.0.113.9', 'pod_version' => '0.2.1', 'last_heartbeat_at' => now(),
        'capabilities' => ['pod.reconcile@1'],
    ], $attributes));
}

test('update agent queues a re-enrol over ssh for a server lifna created', function (): void {
    Queue::fake();
    $server = sshPod();

    $this->actingAs($this->admin)->get(route('admin.servers'))->assertSee('Update agent');
    $this->actingAs($this->admin)->post(route('admin.servers.reenrol', $server))
        ->assertRedirect(route('admin.servers'))->assertSessionHas('success');

    Queue::assertPushed(ReenrolPodOverSshJob::class, 1);
    $this->actingAs($this->admin)->get(route('admin.servers'))->assertSee('Re-enrolling…');

    $this->actingAs($this->admin)->post(route('admin.servers.reenrol', $server));
    Queue::assertPushed(ReenrolPodOverSshJob::class, 1);

    $this->travel(3)->minutes();
    $this->actingAs($this->admin)->get(route('admin.servers'))->assertSee('Waiting for a queue worker to pick this up');
    $this->travel(20)->minutes();
    $this->actingAs($this->admin)->get(route('admin.servers'))->assertDontSee('Waiting for a queue worker')->assertSee('Update agent');
});

test('a running re-enrol says how long it has been going', function (): void {
    $server = sshPod();
    app(PodSshReenrolment::class)->markQueued($server);
    Cache::put('lifna.pod.ssh_reenrol.' . $server->id, ['started_at' => now()->subMinutes(2)->getTimestamp()], 60);

    $this->actingAs($this->admin)->get(route('admin.servers'))->assertSee('Re-enrolling, running for 2 minutes');
});

test('a re-enrol over ssh shows its steps, and the check-in step until the pod reports the new release', function (): void {
    Queue::fake();
    $server = sshPod();
    $reenrolment = app(PodSshReenrolment::class);
    $text = fn (): string => preg_replace('/\s+/', ' ', strip_tags((string) $this->actingAs($this->admin)->get(route('admin.servers'))->getContent()));

    $reenrolment->markQueued($server);
    expect($text())->toContain('Upgrading to v0.3.0')->toContain('Step 1 of 3 · Queued');

    app()->instance(SshRunner::class, new class extends FakeSshRunner
    {
        public function run(string $host, string $privateKey, string $command, int $timeoutSeconds, ?string $expectedHostKey = null): array
        {
            expect(app(PodSshReenrolment::class)->state(Server::sole()))->toHaveKey('started_at');

            return parent::run($host, $privateKey, $command, $timeoutSeconds, $expectedHostKey);
        }
    });
    app(PodSshReenrolment::class)->run($server);

    expect($reenrolment->running($server))->toBeFalse()
        ->and($text())->toContain('Step 3 of 3 · Waiting for check-in');

    $server->update(['pod_version' => 'v0.3.0']);
    expect($text())->not->toContain('Waiting for check-in');
});

test('the job runs the join command as root with lifna\'s key and records success', function (): void {
    $runner = new FakeSshRunner;
    app()->instance(SshRunner::class, $runner);
    $server = sshPod();

    app(PodSshReenrolment::class)->run($server);

    expect($runner->calls)->toHaveCount(1)
        ->and($runner->calls[0]['host'])->toBe('203.0.113.9')
        ->and($runner->calls[0]['key'])->toStartWith('-----BEGIN OPENSSH PRIVATE KEY-----')
        ->and($runner->calls[0]['command'])->toStartWith('set -o pipefail; curl -fsSL ')
        ->and($runner->calls[0]['command'])->toContain("'--version' 'v0.3.0'")
        ->and($runner->calls[0]['command'])->toEndWith('&& sudo systemctl restart lifna-pod')
        ->and($server->fresh()->agent_upgrade)->toMatchArray(['version' => 'v0.3.0', 'status' => 'succeeded', 'via' => 'ssh'])
        ->and(PodEnrolmentToken::where('server_id', $server->id)->whereNull('used_at')->count())->toBe(1);
});

test('a failed install or refused login is recorded and shown', function (Closure $runner, string $error): void {
    app()->instance(SshRunner::class, $runner());
    $server = sshPod();

    app(PodSshReenrolment::class)->run($server);

    expect($server->fresh()->agent_upgrade['status'])->toBe('failed')
        ->and($server->fresh()->agent_upgrade['error'])->toContain($error);
    $page = (string) $this->actingAs($this->admin)->get(route('admin.servers'))->getContent();
    expect(preg_replace('/\s+/', ' ', strip_tags($page)))->toContain('Re-enrol over SSH to v0.3.0 failed');
})->with([
    'installer fails' => [fn (): FakeSshRunner => new FakeSshRunner(1, "line one\nE: Unable to locate package"), 'Unable to locate package'],
    'key refused' => [fn (): FakeSshRunner => new FakeSshRunner(throw: new App\Services\Infrastructure\ServerProviderException("203.0.113.9 refused Lifna's SSH key.")), 'refused'],
]);

test('servers lifna did not create only get the command to run by hand', function (): void {
    Queue::fake();
    $server = sshPod(['provider' => 'manual']);

    $this->actingAs($this->admin)->get(route('admin.servers'))->assertDontSee('Update agent')->assertSee('Re-enrol');
    $this->actingAs($this->admin)->post(route('admin.servers.reenrol', $server))->assertSessionHasErrors('server');

    Queue::assertNothingPushed();
});

test('the first re-enrol pins the server\'s ssh host key and later ones check it', function (): void {
    $runner = new FakeSshRunner(hostKey: 'SHA256:first');
    app()->instance(SshRunner::class, $runner);
    $server = sshPod();

    app(PodSshReenrolment::class)->run($server);
    expect($runner->calls[0]['expected_host_key'])->toBeNull()
        ->and($server->fresh()->ssh_host_key)->toBe('SHA256:first');

    app(PodSshReenrolment::class)->run($server->fresh());
    expect($runner->calls[1]['expected_host_key'])->toBe('SHA256:first')
        ->and($server->fresh()->agent_upgrade['status'])->toBe('succeeded');
});

test('a server answering with a different host key does not get the join command', function (): void {
    app()->instance(SshRunner::class, new FakeSshRunner(hostKey: 'SHA256:impostor'));
    $server = sshPod(['ssh_host_key' => 'SHA256:pinned']);

    app(PodSshReenrolment::class)->run($server);

    expect($server->fresh()->agent_upgrade['status'])->toBe('failed')
        ->and($server->fresh()->agent_upgrade['error'])->toContain('SHA256:impostor')
        ->and($server->fresh()->ssh_host_key)->toBe('SHA256:pinned');
});
