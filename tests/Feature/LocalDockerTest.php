<?php

use App\Exceptions\LocalDockerDisabledException;
use App\Exceptions\ServerExecutionUnavailableException;
use App\Models\Environment;
use App\Models\Site;
use App\Services\LocalDocker;
use App\Services\RealSiteProvisioningService;
use Illuminate\Console\Scheduling\Schedule;

test('local docker is on by default and uses the configured binary', function (): void {
    config(['lifna.docker.binary' => '/usr/local/bin/docker']);

    expect(LocalDocker::enabled())->toBeTrue()
        ->and(LocalDocker::binary())->toBe('/usr/local/bin/docker');
});

test('the binary is refused when local docker is turned off', function (): void {
    config(['lifna.docker.enabled' => false]);

    expect(fn (): string => LocalDocker::binary())
        ->toThrow(LocalDockerDisabledException::class, 'LIFNA_LOCAL_DOCKER=false');
});

test('the refusal is a server execution error so existing handlers stop instead of falling back', function (): void {
    expect(new LocalDockerDisabledException)->toBeInstanceOf(ServerExecutionUnavailableException::class);
});

test('real provisioning refuses container commands when local docker is off', function (): void {
    config(['lifna.docker.enabled' => false]);
    $env = Environment::factory()->for(Site::factory())->create();

    expect(fn (): array => (new RealSiteProvisioningService)->runDrushCommand($env, 'status'))
        ->toThrow(LocalDockerDisabledException::class);
});

function scheduledTaskRuns(string $command): bool
{
    $event = collect(app(Schedule::class)->events())
        ->first(fn ($event): bool => str_contains((string) $event->command, $command));

    expect($event)->not->toBeNull();

    return $event->filtersPass(app());
}

test('docker-driven scheduled tasks are skipped when local docker is off', function (string $command): void {
    config(['lifna.docker.enabled' => false]);

    expect(scheduledTaskRuns($command))->toBeFalse();
})->with([
    'lifna:backup-sites',
    'lifna:sync-backups-offsite',
    'lifna:security-updates',
    'lifna:cleanup-pilot-environments',
    'lifna:cleanup-merged-previews',
    'lifna:collect-usage',
    'lifna:check-environment-health',
    'lifna:run-drupal-cron',
    'lifna:ensure-certificates',
    'lifna:cleanup-tenants',
    'lifna:reap-release-builds',
]);

// Laravel Cloud has no Docker daemon; sites there live on Pods and still need audits, cron and cleanup.
test('site tasks run without local docker when pods serve sites', function (string $command): void {
    config(['lifna.docker.enabled' => false, 'lifna.pod.enabled' => true]);

    expect(scheduledTaskRuns($command))->toBeTrue();
})->with([
    'lifna:security-updates',
    'lifna:cleanup-pilot-environments',
    'lifna:cleanup-merged-previews',
    'lifna:run-drupal-cron',
    'lifna:backup-sites',
    'lifna:check-environment-health',
]);

test('tasks that need the local docker daemon stay off on a pod-only install', function (string $command): void {
    config(['lifna.docker.enabled' => false, 'lifna.pod.enabled' => true]);

    expect(scheduledTaskRuns($command))->toBeFalse();
})->with([
    'lifna:sync-backups-offsite',
    'lifna:ensure-certificates',
    'lifna:cleanup-tenants',
    'lifna:reap-release-builds',
]);

test('usage collection runs without local docker when pods serve sites', function (): void {
    config(['lifna.docker.enabled' => false, 'lifna.pod.enabled' => true]);

    expect(scheduledTaskRuns('lifna:collect-usage'))->toBeTrue();
});

test('docker-driven scheduled tasks still run when local docker is on', function (): void {
    expect(scheduledTaskRuns('lifna:run-drupal-cron'))->toBeTrue()
        ->and(scheduledTaskRuns('lifna:cleanup-tenants'))->toBeTrue();
});

test('control-plane tasks keep running without local docker', function (string $command): void {
    config(['lifna.docker.enabled' => false]);

    expect(scheduledTaskRuns($command))->toBeTrue();
})->with([
    'lifna:enforce-billing-states',
    'lifna:process-payouts',
    'lifna:notify-trial-ending',
    'lifna:verify-domains',
    'lifna:sweep-stale-actions',
    'lifna:expire-exports',
]);

test("Lifna's own database backup is skipped only where it isn't set up", function (bool $docker, bool $enabled, ?string $disk, bool $runs): void {
    config([
        'lifna.docker.enabled' => $docker, 'lifna.backup.control_plane_dump_binary' => 'no-such-dump-tool',
        'lifna.backup.enabled' => $enabled, 'lifna.backup_offsite.disk' => $disk,
    ]);

    expect(scheduledTaskRuns('lifna:backup-control-plane'))->toBe($runs);
})->with([
    'no docker, backups set up' => [false, true, 's3', true],
    'no docker, backups off' => [false, false, 's3', false],
    'no docker, nowhere to keep them' => [false, true, null, false],
    'docker host' => [true, false, null, true],
]);
