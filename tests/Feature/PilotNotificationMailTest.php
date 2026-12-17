<?php

use App\Enums\PilotTaskState;
use App\Models\PilotTask;
use App\Models\SecurityFinding;
use App\Models\Site;
use App\Models\User;
use App\Notifications\PilotSecurityNeedsReviewNotification;
use App\Notifications\PilotSecurityReadyNotification;

/** @param array<string, mixed> $attributes */
function pilotMailTask(Site $site, array $attributes = []): PilotTask
{
    $audit = $site->securityAudits()->create(['status' => 'findings_detected', 'started_at' => now(), 'completed_at' => now()]);
    $core = SecurityFinding::create([
        'site_id' => $site->id,
        'security_audit_id' => $audit->id,
        'package' => 'drupal/core',
        'advisory_id' => 'SA-CORE-2026-004',
        'cve' => 'CVE-2026-1234',
        'title' => 'Access bypass | cache poisoning',
        'severity' => 'high',
        'installed_version' => '11.2.0',
        'fixed_version' => '11.2.1',
        'advisory_url' => 'https://www.drupal.org/sa-core-2026-004',
        'status' => 'actionable',
        'detected_at' => now(),
    ]);
    $twig = SecurityFinding::create([
        'site_id' => $site->id,
        'security_audit_id' => $audit->id,
        'package' => 'twig/twig',
        'advisory_id' => 'GHSA-abcd-1234',
        'title' => 'Sandbox escape',
        'severity' => 'CRITICAL',
        'installed_version' => '3.10.0',
        'status' => 'actionable',
        'detected_at' => now(),
    ]);

    // Batched audit runs link findings through the pivot and leave security_finding_id empty.
    $task = PilotTask::create([
        'site_id' => $site->id,
        'type' => 'security_update',
        'security_audit_id' => $audit->id,
        'state' => PilotTaskState::Detected,
        'branch' => 'pilot/security/run-' . $audit->id,
        ...$attributes,
    ]);
    $task->findings()->sync([$core->id, $twig->id]);

    return $task->refresh();
}

test('needs review email names the site, packages, severity and why Pilot stopped', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id, 'name' => 'Acme Shop', 'slug' => 'acme-shop']);
    $task = pilotMailTask($site);
    $task->events()->create(['site_id' => $site->id, 'type' => 'task_state_changed', 'status' => PilotTaskState::NeedsReview->value, 'message' => 'Composer audit still reports SA-CORE-2026-004 for drupal/core.']);
    $task->validations()->create(['type' => 'config_export', 'status' => 'needs_review', 'output' => "Database updates changed this configuration:\nsystem.site (Different)\nviews.view.content (Different)"]);

    $mail = (new PilotSecurityNeedsReviewNotification($task))->toMail($user);
    $html = (string) $mail->render();

    expect($mail->subject)->toBe('[Lifna] Critical security update needs review — Acme Shop')
        ->and($html)->toContain('Acme Shop')
        ->toContain('drupal/core')
        ->toContain('11.2.0 → 11.2.1')
        ->toContain('twig/twig')
        ->toContain('CVE-2026-1234')
        ->toContain('https://www.drupal.org/sa-core-2026-004')
        ->toContain('GHSA-abcd-1234')
        ->toContain('Access bypass | cache poisoning')
        ->toContain('Critical')
        ->toContain('as soon as you can')
        ->toContain('Why the update stopped')
        ->toContain('Composer audit still reports SA-CORE-2026-004 for drupal/core.')
        ->toContain('system.site (Different)')
        ->toContain('views.view.content (Different)')
        ->toContain('Production was not changed.')
        ->toContain(route('security-updates.show', ['acme-shop', $task]))
        ->not->toContain('A Pilot security update needs manual review.');
});

test('ready email explains why the pull request waits for a person and links it', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id, 'name' => 'Acme Shop', 'slug' => 'acme-shop']);
    $task = pilotMailTask($site, ['ci_status' => 'passed', 'pull_request_url' => 'https://github.com/acme/shop/pull/42']);
    $task->events()->create(['site_id' => $site->id, 'type' => 'auto_merge_skipped', 'status' => 'ready_for_review', 'message' => 'Database updates changed Drupal configuration, so the pull request is waiting for a person to review it.']);

    $mail = (new PilotSecurityReadyNotification($task))->toMail($user);
    $html = (string) $mail->render();

    expect($mail->subject)->toBe('[Lifna] Critical security update ready for review — Acme Shop')
        ->and($html)->toContain('Why it needs review')
        ->toContain('Database updates changed Drupal configuration')
        ->toContain('https://github.com/acme/shop/pull/42')
        ->toContain('CI: Passed')
        ->toContain(route('security-updates.show', ['acme-shop', $task]));
});

test('security email subject leaves severity out when advisories are not rated', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id, 'name' => 'Acme Shop']);
    $task = pilotMailTask($site);
    $task->advisoryFindings()->each(fn (SecurityFinding $finding) => $finding->update(['severity' => null]));

    $mail = (new PilotSecurityNeedsReviewNotification($task->refresh()))->toMail($user);

    expect($mail->subject)->toBe('[Lifna] Security update needs review — Acme Shop')
        ->and($task->highestSeverity())->toBeNull()
        ->and((string) $mail->render())->toContain('Not rated');
});

test('highest severity ranks advisories case insensitively', function (): void {
    $site = Site::factory()->create();
    $task = pilotMailTask($site);

    expect($task->highestSeverity())->toBe('critical')
        ->and($task->isUrgent())->toBeTrue();
});

test('ready email for a major upgrade leads with the warning and keeps severity and site', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id, 'name' => 'Acme Shop']);
    $task = pilotMailTask($site);
    $task->validations()->create(['type' => 'major_upgrade', 'status' => 'needs_review', 'output' => 'twig/twig: 3.10.0 → 4.0.1 (composer.json constraint added as ^4.0)']);

    $mail = (new PilotSecurityReadyNotification($task))->toMail($user);

    expect($mail->subject)->toBe('[Lifna] Major upgrade needs careful review — Critical security update for Acme Shop')
        ->and((string) $mail->render())->toContain('Major version upgrade')
        ->toContain('twig/twig: 3.10.0 → 4.0.1')
        ->toContain('will not be merged automatically');
});

/** @param array<string, mixed> $attributes */
function webformFinding(Site $site, int $number, string $risk, string $issue, array $attributes = []): SecurityFinding
{
    return SecurityFinding::create([
        'site_id' => $site->id,
        'security_audit_id' => $site->securityAudits()->firstOrCreate([], ['status' => 'findings_detected', 'started_at' => now()])->id,
        'package' => 'drupal/webform',
        'advisory_id' => sprintf('SA-CONTRIB-2026-%04d', $number),
        'cve' => 'CVE-2026-' . (148000 + $number),
        'title' => "Webform - {$risk} - {$issue} - " . sprintf('SA-CONTRIB-2026-%04d', $number),
        'advisory_url' => 'https://www.drupal.org/sa-contrib-2026-' . $number,
        'status' => 'actionable',
        'detected_at' => now(),
        ...$attributes,
    ]);
}

test('drupal advisory severity and short title come from the advisory title', function (): void {
    $site = Site::factory()->create();

    expect(webformFinding($site, 1, 'Critical', 'Cross-site scripting')->normalisedSeverity())->toBe('critical')
        ->and(webformFinding($site, 2, 'Highly critical', 'Remote code execution')->normalisedSeverity())->toBe('critical')
        ->and(webformFinding($site, 3, 'Moderately critical', 'Access bypass')->normalisedSeverity())->toBe('medium')
        ->and(webformFinding($site, 4, 'Less critical', 'Information disclosure')->normalisedSeverity())->toBe('low')
        ->and(webformFinding($site, 5, 'Critical', 'Server-side request forgery')->shortTitle())->toBe('Server-side request forgery')
        ->and(webformFinding($site, 6, 'Critical', 'Path traversal', ['severity' => 'high'])->normalisedSeverity())->toBe('high');
});

test('needs review email groups many advisories for one package into one entry', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id, 'name' => 'Eden Architecture']);
    $task = pilotMailTask($site);
    $findings = collect(range(1, 7))->map(fn (int $number): SecurityFinding => webformFinding(
        $site,
        $number,
        $number === 7 ? 'Critical' : 'Moderately critical',
        $number === 7 ? 'Remote code execution' : 'Cross-site scripting',
        ['installed_version' => '6.2.3', 'fixed_version' => $number === 3 ? '6.2.9' : '6.2.8'],
    ));
    $task->findings()->attach($findings->pluck('id'));

    $html = (string) (new PilotSecurityNeedsReviewNotification($task->refresh()))->toMail($user)->render();

    expect(substr_count($html, 'drupal/webform'))->toBe(1)
        ->and($html)->toContain('7 advisories:</strong> 1 critical, 6 medium')
        ->toContain('Update: 6.2.3 → 6.2.9')
        ->toContain('Remote code execution')
        ->toContain('CVE-2026-148007')
        ->toContain('2 more advisories on the update run page')
        ->not->toContain('Webform - Moderately critical')
        ->not->toContain('Not rated')
        ->and(strpos($html, 'Remote code execution'))->toBeLessThan(strpos($html, 'Cross-site scripting'));
});

test('needs review email leaves the version out when it is unknown', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id]);
    $task = pilotMailTask($site);
    $task->findings()->sync([webformFinding($site, 1, 'Critical', 'Access bypass')->id]);

    $html = (string) (new PilotSecurityNeedsReviewNotification($task->refresh()))->toMail($user)->render();

    expect($html)->not->toContain('latest safe')
        ->not->toContain('? →')
        ->not->toContain('Update:')
        ->and($task->highestSeverity())->toBe('critical');
});

test('needs review email explains a preview that did not start without raw container logs', function (): void {
    $user = User::factory()->create();
    $site = Site::factory()->create(['user_id' => $user->id]);
    $task = pilotMailTask($site);
    $task->events()->create(['site_id' => $site->id, 'type' => 'task_state_changed', 'status' => PilotTaskState::NeedsReview->value, 'message' => "Container lifna-eden-security-121 did not create a Drupal document root. Recent container logs:\n[lifna] lifna.settings.php loader placed last.\n127.0.0.1 - - [10/Dec/2026:03:18:15 +0000] \"GET /lifna-healthz HTTP/1.1\" 200 308"]);

    $html = (string) (new PilotSecurityNeedsReviewNotification($task))->toMail($user)->render();

    expect($html)->toContain('preview copy of the site did not start')
        ->toContain('The full details are on the update run page.')
        ->not->toContain('lifna-healthz')
        ->not->toContain('lifna-eden-security-121');
});

test('stop reason summary drops command output after the failing step', function (string $raw, string $expected, bool $trimmed): void {
    expect(app(App\Services\PilotReasonSummarizer::class)->summarize($raw))->toBe(['summary' => $expected, 'trimmed' => $trimmed]);
})->with([
    'short reason kept' => ['Required repository CI failed.', 'Required repository CI failed.', false],
    'drush output dropped' => ["drush updb failed on a copy of production: \n [error] SQLSTATE[42S22]: Column not found\n [error] Update failed", 'drush updb failed on a copy of production.', true],
    'blockers paragraph dropped' => ["SA-1 for twig/twig is only fixed in 4.x, and Pilot could not upgrade.\n\ndrupal/core requires twig/twig (^3)", 'SA-1 for twig/twig is only fixed in 4.x, and Pilot could not upgrade.', true],
]);
