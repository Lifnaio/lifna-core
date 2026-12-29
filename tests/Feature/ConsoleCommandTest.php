<?php

use App\Jobs\RunConsoleCommandJob;
use App\Models\Action;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use App\Services\MockSiteProvisioningService;
use App\Services\SiteProvisioningService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

function consoleSite(array $attributes = []): array
{
    $user = User::factory()->create(['account_type' => 'customer']);
    $site = Site::factory()->for($user)->create(['slug' => 'acme']);
    $env = Environment::factory()->for($site)->create([
        'name' => 'develop', 'slug' => 'develop', 'type' => 'development', 'status' => 'active', 'server_path' => '/srv/lifna/acme/develop', ...$attributes,
    ]);

    return [$user, $site, $env];
}

function fakeConsoleOutput(array $result): MockSiteProvisioningService
{
    $provisioner = new class($result) extends MockSiteProvisioningService
    {
        /** @var list<string> */
        public array $commands = [];

        public function __construct(private readonly array $result) {}

        public function runDeployCommand(Environment $env, string $command): array
        {
            $this->commands[] = $command;

            return $this->result;
        }
    };
    app()->instance(SiteProvisioningService::class, $provisioner);

    return $provisioner;
}

test('a command runs in the environment and its output comes back to the person who ran it', function (): void {
    [$user, $site, $env] = consoleSite();
    $provisioner = fakeConsoleOutput(['success' => true, 'output' => "Ada Example <ada@acme.example>\n", 'exit_code' => 0]);

    $url = $this->actingAs($user)
        ->postJson(route('environments.console-run', [$site->slug, $env->slug]), ['command' => ' drush user:information 1 '])
        ->assertAccepted()
        ->json('result_url');

    $this->getJson($url)
        ->assertOk()
        ->assertJson(['running' => false, 'success' => true, 'output' => "Ada Example <ada@acme.example>\n", 'exit_code' => 0]);

    $action = Action::where('type', 'console_command')->sole();
    expect($provisioner->commands)->toBe(['drush user:information 1'])
        ->and($action->status)->toBe('success')
        ->and($action->message)->toBe('drush user:information 1')
        ->and($action->activity_title)->toBe('Console command completed')
        ->and($action->log)->not->toContain('ada@acme.example');
});

test('a failed command reports its exit code', function (): void {
    [$user, $site, $env] = consoleSite();
    fakeConsoleOutput(['success' => false, 'output' => 'Command "nope" is not defined.', 'exit_code' => 1]);

    $url = $this->actingAs($user)
        ->postJson(route('environments.console-run', [$site->slug, $env->slug]), ['command' => 'drush nope'])
        ->json('result_url');

    $this->getJson($url)->assertJson(['success' => false, 'exit_code' => 1, 'output' => 'Command "nope" is not defined.']);
    expect(Action::where('type', 'console_command')->sole()->message)->toBe('drush nope (exit code 1)');
});

test('secrets in a command are kept out of the activity log', function (): void {
    [$user, $site, $env] = consoleSite();
    $provisioner = fakeConsoleOutput(['success' => true, 'output' => '', 'exit_code' => 0]);

    $this->actingAs($user)
        ->postJson(route('environments.console-run', [$site->slug, $env->slug]), ['command' => 'drush user:password editor --password=hunter2'])
        ->assertAccepted();

    $action = Action::where('type', 'console_command')->sole();
    expect($provisioner->commands[0])->toContain('hunter2')
        ->and($action->message)->not->toContain('hunter2')
        ->and($action->log)->not->toContain('hunter2');
});

test('a waiting command is stored encrypted, not in the queue payload', function (): void {
    Queue::fake();
    [$user, $site, $env] = consoleSite();

    $this->actingAs($user)
        ->postJson(route('environments.console-run', [$site->slug, $env->slug]), ['command' => 'drush sset example.key hidden-value'])
        ->assertAccepted();

    $action = Action::where('type', 'console_command')->sole();
    Queue::assertPushedOn('provisioning', RunConsoleCommandJob::class, fn (RunConsoleCommandJob $job): bool => $job->actionId === $action->id && ! str_contains(serialize($job), 'hidden-value'));
    expect(Cache::get("console-command:{$action->id}"))->not->toContain('hidden-value');
});

test('production commands need confirming', function (): void {
    [$user, $site, $env] = consoleSite(['name' => 'main', 'slug' => 'main', 'type' => 'production']);
    $provisioner = fakeConsoleOutput(['success' => true, 'output' => '', 'exit_code' => 0]);
    $url = route('environments.console-run', [$site->slug, $env->slug]);

    $this->actingAs($user)->postJson($url, ['command' => 'drush cr'])->assertJsonValidationErrors('confirm_production');
    expect($provisioner->commands)->toBe([]);

    $this->postJson($url, ['command' => 'drush cr', 'confirm_production' => true])->assertAccepted();
    expect($provisioner->commands)->toBe(['drush cr']);
});

test('only one command runs on an environment at a time, and only while it is live', function (): void {
    Queue::fake();
    [$user, $site, $env] = consoleSite();
    $url = route('environments.console-run', [$site->slug, $env->slug]);

    $this->actingAs($user)->postJson($url, ['command' => 'drush cr'])->assertAccepted();
    $this->postJson($url, ['command' => 'drush cr'])->assertConflict();

    Action::where('type', 'console_command')->update(['status' => 'success']);
    $env->update(['status' => 'deploying']);
    $this->postJson($url, ['command' => 'drush cr'])->assertConflict();
});

test('a command cancelled while it waits never runs', function (): void {
    Queue::fake();
    [$user, $site, $env] = consoleSite();
    $provisioner = fakeConsoleOutput(['success' => true, 'output' => '', 'exit_code' => 0]);
    $this->actingAs($user)->postJson(route('environments.console-run', [$site->slug, $env->slug]), ['command' => 'drush cr']);

    $action = Action::where('type', 'console_command')->sole();
    $action->update(['status' => 'cancelled']);
    app()->call([new RunConsoleCommandJob($action->id), 'handle']);

    expect($provisioner->commands)->toBe([])
        ->and($action->fresh()->status)->toBe('cancelled');
});

test('an interrupted command is closed as failed', function (): void {
    Queue::fake();
    [$user, $site, $env] = consoleSite();
    $this->actingAs($user)->postJson(route('environments.console-run', [$site->slug, $env->slug]), ['command' => 'drush cr']);

    $action = Action::where('type', 'console_command')->sole();
    (new RunConsoleCommandJob($action->id))->failed(null);

    expect($action->fresh()->status)->toBe('failed');
    $this->getJson(route('environments.console-result', [$site->slug, $env->slug, $action->id]))
        ->assertJson(['running' => false, 'output' => 'The command was interrupted before it finished. It may have done part of its work.']);
});

test('people who cannot manage the site can neither run commands nor read their output', function (): void {
    [$owner, $site, $env] = consoleSite();
    fakeConsoleOutput(['success' => true, 'output' => 'private', 'exit_code' => 0]);
    $url = $this->actingAs($owner)
        ->postJson(route('environments.console-run', [$site->slug, $env->slug]), ['command' => 'drush status'])
        ->json('result_url');

    $this->actingAs(User::factory()->create())->getJson($url)->assertForbidden();
    $this->postJson(route('environments.console-run', [$site->slug, $env->slug]), ['command' => 'drush status'])->assertForbidden();
});

test('command output is only for the person who ran it', function (): void {
    [$owner, $site, $env] = consoleSite();
    $action = Action::create([
        'site_id' => $site->id, 'environment_id' => $env->id, 'user_id' => User::factory()->create()->id,
        'type' => 'console_command', 'status' => 'success', 'message' => 'drush status',
    ]);

    $this->actingAs($owner)
        ->getJson(route('environments.console-result', [$site->slug, $env->slug, $action->id]))
        ->assertNotFound();
});

test('the environment page offers one command at a time where there is no live console', function (): void {
    config(['lifna.shell.token_secret' => null, 'lifna.shell.webhook_secret' => null]);
    [$user, $site, $env] = consoleSite();

    $this->actingAs($user)->get(route('environments.show', [$site->slug, $env->slug]))
        ->assertOk()
        ->assertSeeInOrder(['id="console"', 'data-lifna-open="console-dialog"', '<dialog id="console-dialog"', 'data-console'], false)
        ->assertSee(route('environments.console-run', [$site->slug, $env->slug]), false)
        ->assertDontSee('lifna shell')
        ->assertDontSee('id="shell-modal"', false);

    config(['lifna.shell.token_secret' => 'token-secret', 'lifna.shell.webhook_secret' => 'webhook-secret']);
    $this->get(route('environments.show', [$site->slug, $env->slug]))
        ->assertOk()
        ->assertSeeInOrder(['id="console"', 'data-shell-open'], false)
        ->assertSee('lifna shell ' . $site->slug)
        ->assertDontSee('id="console-command"', false);
});
