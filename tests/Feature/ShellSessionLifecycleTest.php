<?php

use App\Models\Action;
use App\Models\Environment;
use App\Models\ShellSession;
use App\Models\Site;
use App\Models\User;
use App\Services\ShellSessionLifecycleService;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    config()->set('lifna.shell.token_secret', 'shell-test-secret');
    config()->set('lifna.shell.webhook_secret', 'webhook-test-secret');
    config()->set('lifna.shell.session_ttl_seconds', 300);
    $this->user = User::factory()->create(['account_type' => 'customer']);
    $this->site = Site::factory()->for($this->user)->create();
    $this->env = Environment::factory()->for($this->site)->create(['status' => 'active']);
});

test('shell action waits for broker confirmation before running', function (): void {
    $this->actingAs($this->user)
        ->postJson(route('environments.shell-start', [$this->site->slug, $this->env->slug]))
        ->assertOk();

    $session = ShellSession::firstOrFail();
    expect($session->action->status)->toBe('pending')
        ->and($session->action->message)->toContain('Waiting for console connection');

    config()->set('lifna.shell.webhook_secret', 'webhook-test-secret');
    $body = json_encode(['event' => 'connected', 'jti' => $session->jti]);
    $this->call('POST', route('webhooks.shell.event'), [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_LIFNA_SIGNATURE' => 'sha256=' . hash_hmac('sha256', $body, 'webhook-test-secret'),
    ], $body)->assertOk();

    expect($session->fresh()->connected_at)->not->toBeNull()
        ->and($session->action->fresh()->status)->toBe('running');
});

test('stale shell attempts expire independently of worker timeout without changing environment state', function (): void {
    $this->env->update(['status' => 'deploying']);
    $action = Action::create([
        'site_id' => $this->site->id, 'environment_id' => $this->env->id,
        'user_id' => $this->user->id, 'type' => 'shell', 'status' => 'running',
        'started_at' => now()->subMinutes(11),
    ]);
    $session = ShellSession::create([
        'environment_id' => $this->env->id, 'user_id' => $this->user->id,
        'action_id' => $action->id, 'jti' => 'expired-attempt', 'issued_at' => now()->subMinutes(11),
    ]);

    $this->artisan('lifna:sweep-stale-actions', ['--minutes' => 35])->assertExitCode(0);
    expect($session->fresh()->close_reason)->toBe('token_expired_unused')
        ->and($session->fresh()->ended_at)->not->toBeNull()
        ->and($action->fresh()->status)->toBe('failed')
        ->and($action->fresh()->log)->toContain('Console connection was not confirmed')
        ->and($this->env->fresh()->status)->toBe('deploying');

    $log = $action->fresh()->log;
    $this->artisan('lifna:sweep-stale-actions', ['--minutes' => 35])->assertExitCode(0);
    app(ShellSessionLifecycleService::class)->connected($session);
    expect($action->fresh()->log)->toBe($log)
        ->and($action->fresh()->status)->toBe('failed')
        ->and($session->fresh()->connected_at)->toBeNull();
});

test('cleanup preserves connected shells and unexpired attempts', function (bool $connected): void {
    $issuedAt = $connected ? now()->subHours(2) : now()->subMinutes(5);
    $action = Action::create([
        'site_id' => $this->site->id, 'environment_id' => $this->env->id,
        'type' => 'shell', 'status' => $connected ? 'running' : 'pending', 'started_at' => $issuedAt,
    ]);
    DB::table('actions')->where('id', $action->id)->update(['updated_at' => $issuedAt]);
    $session = ShellSession::create([
        'environment_id' => $this->env->id, 'user_id' => $this->user->id,
        'action_id' => $action->id, 'jti' => 'preserved-attempt', 'issued_at' => $issuedAt,
        'connected_at' => $connected ? $issuedAt : null,
    ]);

    $this->artisan('lifna:sweep-stale-actions', ['--minutes' => 1])->assertExitCode(0);
    expect($session->fresh()->ended_at)->toBeNull()
        ->and($action->fresh()->status)->toBe($connected ? 'running' : 'pending');
})->with([true, false]);

test('console start explains when the console is not set up on this install', function (): void {
    config()->set('lifna.shell.token_secret', null);

    $this->actingAs($this->user)
        ->postJson(route('environments.shell-start', [$this->site->slug, $this->env->slug]))
        ->assertStatus(503)
        ->assertJson(['error' => "The console isn't available on this Lifna install yet."]);

    expect(ShellSession::count())->toBe(0)
        ->and(Action::where('type', 'shell')->count())->toBe(0);
});

test('console button is disabled when the console is not set up on this install', function (): void {
    config()->set('lifna.shell.webhook_secret', null);

    $this->actingAs($this->user)
        ->get(route('environments.show', [$this->site->slug, $this->env->slug]))
        ->assertOk()
        ->assertSeeInOrder(['data-shell-open', 'disabled', 'title="The console isn\'t available on this Lifna install yet."', 'Console'], false);
});
