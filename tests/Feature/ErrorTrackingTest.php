<?php

use App\Models\Deployment;
use App\Models\Environment;
use App\Models\ErrorEvent;
use App\Models\ErrorIssue;
use App\Models\Site;
use App\Models\User;
use App\Notifications\ErrorIssueNotification;
use App\Services\SiteSettingsGenerator;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;

beforeEach(function (): void {
    config(['lifna.error_tracking.enabled' => true]);
});

function errorPayload(array $overrides = []): array
{
    return array_replace([
        'type' => 'Error',
        'message' => 'Class "Resend" not found',
        'file' => '/var/www/html/web/modules/custom/invite/src/InvitationService.php',
        'line' => 129,
        'frames' => [
            [
                'file' => '/var/www/html/web/modules/custom/invite/src/InvitationService.php',
                'line' => 129,
                'function' => 'Drupal\invite\InvitationService->send()',
                'context' => ['128' => '    {', '129' => '        Resend::emails()->send($mail);', '130' => '    }'],
            ],
            ['file' => 'web/core/lib/Drupal/Core/DrupalKernel.php', 'line' => 700, 'function' => 'Drupal\Core\DrupalKernel->handle()', 'context' => []],
            ['file' => 'vendor/symfony/http-kernel/HttpKernel.php', 'line' => 182, 'function' => 'Symfony\Component\HttpKernel\HttpKernel->handle()', 'context' => []],
        ],
        'user_hash' => str_repeat('a', 64),
        'request' => ['method' => 'POST', 'path' => '/invite?token=secret'],
        'runtime' => ['php' => '8.4.1', 'drupal' => '11.1.0'],
    ], $overrides);
}

function postError(Environment $env, array $payload, ?string $key = null)
{
    return test()->withToken($key ?? $env->errorTrackingKey())
        ->postJson(route('api.lifna.errors.store', $env->id), $payload);
}

test('ingest creates an issue grouped by fingerprint with the deployed commit', function (): void {
    Notification::fake();
    $site = Site::factory()->create();
    $env = Environment::factory()->create(['site_id' => $site->id]);
    Deployment::create([
        'site_id' => $site->id, 'environment_id' => $env->id, 'branch' => 'main', 'commit_hash' => '68f86d9abcdef',
        'status' => 'success', 'trigger' => 'manual', 'finished_at' => now(),
    ]);

    postError($env, errorPayload())->assertStatus(202)->assertJson(['accepted' => true]);
    postError($env, errorPayload(['user_hash' => str_repeat('b', 64)]))->assertStatus(202);

    $issue = ErrorIssue::sole();
    expect($issue->environment_id)->toBe($env->id)
        ->and($issue->occurrences)->toBe(2)
        ->and($issue->file)->toBe('web/modules/custom/invite/src/InvitationService.php')
        ->and($issue->first_seen_commit)->toBe('68f86d9abcdef')
        ->and($issue->shortCommit())->toBe('68f86d9')
        ->and($issue->impactedUsers())->toBe(2)
        ->and(ErrorEvent::first()->path)->toBe('/invite');
});

test('messages that differ only by ids group into one issue', function (): void {
    Notification::fake();
    $env = Environment::factory()->create();

    postError($env, errorPayload(['message' => 'Node 12 failed to load']));
    postError($env, errorPayload(['message' => 'Node 4410 failed to load']));
    postError($env, errorPayload(['message' => 'Something else entirely']));

    expect(ErrorIssue::count())->toBe(2);
});

test('ingest rejects a wrong key, another environment key and a disabled feature', function (): void {
    $env = Environment::factory()->create();
    $other = Environment::factory()->create();

    postError($env, errorPayload(), 'nope')->assertForbidden();
    postError($env, errorPayload(), $other->errorTrackingKey())->assertForbidden();

    config(['lifna.error_tracking.enabled' => false]);
    postError($env, errorPayload())->assertNotFound();

    expect(ErrorIssue::count())->toBe(0);
});

test('personal data is scrubbed before it is stored', function (): void {
    Notification::fake();
    $env = Environment::factory()->create();

    postError($env, errorPayload([
        'message' => 'Mail to jane.doe@example.com from 192.168.1.20 failed with sk_live_abcdefghijklmnopqrstu',
        'user_hash' => 'jane@example.com',
    ]));

    $issue = ErrorIssue::sole();
    expect($issue->message)->not->toContain('jane.doe@example.com')
        ->and($issue->message)->not->toContain('192.168.1.20')
        ->and($issue->message)->not->toContain('sk_live_')
        ->and($issue->message)->toContain('[REDACTED:email]')
        ->and(ErrorEvent::sole()->user_hash)->toBeNull();
});

test('new issues and regressions email the site owner, repeats do not', function (): void {
    Notification::fake();
    $owner = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $owner->id]);
    $env = Environment::factory()->create(['site_id' => $site->id]);

    postError($env, errorPayload());
    postError($env, errorPayload());
    Notification::assertSentToTimes($owner, ErrorIssueNotification::class, 1);

    $issue = ErrorIssue::sole();
    $issue->update(['status' => ErrorIssue::STATUS_RESOLVED, 'resolved_at' => now()]);
    postError($env, errorPayload());

    Notification::assertSentTo($owner, ErrorIssueNotification::class, fn (ErrorIssueNotification $n): bool => $n->regressed);
    expect($issue->fresh()->status)->toBe(ErrorIssue::STATUS_OPEN)
        ->and($issue->fresh()->resolved_at)->toBeNull();
});

test('ignored issues stay ignored and silent', function (): void {
    Notification::fake();
    $owner = User::factory()->create();
    $env = Environment::factory()->create(['site_id' => Site::factory()->create(['user_id' => $owner->id])->id]);

    postError($env, errorPayload());
    ErrorIssue::sole()->update(['status' => ErrorIssue::STATUS_IGNORED]);
    postError($env, errorPayload());

    expect(ErrorIssue::sole()->status)->toBe(ErrorIssue::STATUS_IGNORED)
        ->and(ErrorIssue::sole()->occurrences)->toBe(2);
    Notification::assertSentToTimes($owner, ErrorIssueNotification::class, 1);
});

test('over the hourly budget only existing issues are counted and nothing is stored', function (): void {
    Notification::fake();
    config(['lifna.error_tracking.events_per_hour' => 2]);
    $env = Environment::factory()->create();
    RateLimiter::clear("error-tracking:environment:{$env->id}");

    postError($env, errorPayload());
    postError($env, errorPayload());
    postError($env, errorPayload());
    postError($env, errorPayload(['message' => 'A brand new failure']))->assertJson(['accepted' => false]);

    expect(ErrorIssue::count())->toBe(1)
        ->and(ErrorIssue::sole()->occurrences)->toBe(3)
        ->and(ErrorEvent::count())->toBe(2);
});

test('issues page lists and shows issues with vendor frames collapsed', function (): void {
    Notification::fake();
    $owner = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $owner->id]);
    $env = Environment::factory()->create(['site_id' => $site->id]);
    postError($env, errorPayload());
    $issue = ErrorIssue::sole();

    $this->actingAs($owner)
        ->get(route('environments.issues', [$site->slug, $env->slug]))
        ->assertOk()
        ->assertSee('Class &quot;Resend&quot; not found', false);

    $this->actingAs($owner)
        ->get(route('environments.issues.show', [$site->slug, $env->slug, $issue->id]))
        ->assertOk()
        ->assertSee('Drupal\invite\InvitationService-&gt;send()', false)
        ->assertSee('Resend::emails()-&gt;send($mail);', false)
        ->assertSee('2 vendor frames');
});

test('issue pages are gated on site update permission and the feature flag', function (): void {
    Notification::fake();
    $site = Site::factory()->create();
    $env = Environment::factory()->create(['site_id' => $site->id]);
    postError($env, errorPayload());
    $issue = ErrorIssue::sole();

    $this->actingAs(User::factory()->create())
        ->get(route('environments.issues.show', [$site->slug, $env->slug, $issue->id]))
        ->assertForbidden();

    config(['lifna.error_tracking.enabled' => false]);
    $this->actingAs($site->user)
        ->get(route('environments.issues', [$site->slug, $env->slug]))
        ->assertNotFound();
});

test('an issue from another environment cannot be opened through this one', function (): void {
    Notification::fake();
    $owner = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $owner->id]);
    $env = Environment::factory()->create(['site_id' => $site->id]);
    $otherEnv = Environment::factory()->create();
    postError($otherEnv, errorPayload());

    $this->actingAs($owner)
        ->get(route('environments.issues.show', [$site->slug, $env->slug, ErrorIssue::sole()->id]))
        ->assertNotFound();
});

test('owner can resolve, ignore and reopen an issue', function (): void {
    Notification::fake();
    $owner = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $owner->id]);
    $env = Environment::factory()->create(['site_id' => $site->id]);
    postError($env, errorPayload());
    $issue = ErrorIssue::sole();
    $url = route('environments.issues.update', [$site->slug, $env->slug, $issue->id]);

    $this->actingAs($owner)->patch($url, ['status' => 'resolved'])->assertRedirect();
    expect($issue->fresh()->status)->toBe('resolved')->and($issue->fresh()->resolved_at)->not->toBeNull();

    $this->actingAs($owner)->patch($url, ['status' => 'ignored'])->assertRedirect();
    expect($issue->fresh()->status)->toBe('ignored')->and($issue->fresh()->resolved_at)->toBeNull();

    $this->actingAs($owner)->patch($url, ['status' => 'open'])->assertRedirect();
    expect($issue->fresh()->status)->toBe('open');

    $this->actingAs($owner)->patch($url, ['status' => 'deleted'])->assertSessionHasErrors('status');
});

test('old events and stale issues are pruned after the retention window', function (): void {
    Notification::fake();
    $env = Environment::factory()->create();
    postError($env, errorPayload());
    ErrorEvent::query()->update(['created_at' => now()->subDays(31)]);
    ErrorIssue::query()->update(['last_seen_at' => now()->subDays(31)]);

    $this->artisan('model:prune', ['--model' => [ErrorEvent::class, ErrorIssue::class]])->assertSuccessful();

    expect(ErrorEvent::count())->toBe(0)->and(ErrorIssue::count())->toBe(0);
});

test('settings wire the reporter in only when error tracking is enabled', function (): void {
    $site = Site::factory()->create(['email_use_platform_relay' => false]);
    $env = Environment::factory()->create(['site_id' => $site->id]);

    $out = (new SiteSettingsGenerator)->generate($env->fresh()->load('site'));
    expect($out)->toContain('Error tracking (managed by Lifna)')
        ->and($out)->toContain("/api/lifna/v1/environments/{$env->id}/errors")
        ->and($out)->toContain($env->errorTrackingKey())
        ->and($out)->toContain("\$settings['container_yamls'][] = '/usr/local/share/lifna/error-reporter/reporter.services.yml';")
        ->and($out)->toContain('\Lifna\ErrorReporter\Reporter::boot(');

    config(['lifna.error_tracking.enabled' => false]);
    expect((new SiteSettingsGenerator)->generate($env->fresh()->load('site')))->not->toContain('error-reporter');
});
