<?php

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

test('runner stops polling completed installs, retries pending installs and runs one repair pass after', function (bool $pending, int $completeOn, int $expectedPasses, int $fastSleeps, int $slowSleeps): void {
    $directory = sys_get_temp_dir() . '/lifna-healing-' . bin2hex(random_bytes(6));
    File::ensureDirectoryExists($directory . '/vendor/bin');
    File::ensureDirectoryExists($directory . '/web/sites/default');
    touch($directory . '/vendor/bin/drush');
    touch($directory . '/web/sites/default/settings.php');

    if ($pending) {
        touch($directory . '/.lifna-install-pending');
    }

    $entrypoint = file_get_contents(base_path('docker/drupal-runner/entrypoint.sh'));
    $start = strpos($entrypoint, 'if [ -f /var/www/html/vendor/bin/drush ]');
    $end = strpos($entrypoint, 'exec "$@"', $start);
    $script = substr($entrypoint, $start, $end - $start);
    $script = str_replace(
        ['/var/www/html', '/usr/local/bin/lifna-heal', '/var/log/lifna-heal.log', ') &'],
        [$directory, 'heal', $directory . '/heal.log', ')'],
        $script,
    );

    $harness = <<<'BASH'
set -e
heal() {
    echo "pass $*" >> "$FIXTURE/passes"
    count=$(wc -l < "$FIXTURE/passes")
    if [ "$count" -eq "$COMPLETE_ON" ]; then
        rm -f "$FIXTURE/.lifna-install-pending"
    fi
    # A transient repair failure must not terminate pending installation retries.
    if [ "$count" -eq 2 ]; then return 1; fi
}
sleep() { echo "$1" >> "$FIXTURE/sleeps"; }
BASH;

    try {
        $process = new Process(['bash', '-c', $harness . "\n" . $script], null, [
            'FIXTURE' => $directory,
            'DRUPAL_DOCROOT' => $directory . '/web',
            'COMPLETE_ON' => (string) $completeOn,
        ]);
        $process->setTimeout(10)->mustRun();

        $passes = file($directory . '/passes', FILE_IGNORE_NEW_LINES);
        $sleeps = file_exists($directory . '/sleeps') ? file($directory . '/sleeps', FILE_IGNORE_NEW_LINES) : [];

        expect($passes)->toHaveCount($expectedPasses)
            ->and(array_count_values($sleeps)['15'] ?? 0)->toBe($fastSleeps)
            ->and(array_count_values($sleeps)['60'] ?? 0)->toBe($slowSleeps)
            ->and(file_exists($directory . '/.lifna-install-pending'))->toBeFalse()
            // Startup always runs a forced pass; once the loop has polled, a final forced pass follows.
            ->and(array_count_values($passes)['pass --force'])->toBe($expectedPasses > 1 ? 2 : 1)
            ->and(end($passes))->toBe('pass --force');
    } finally {
        File::deleteDirectory($directory);
    }
})->with([
    'established installation' => [false, 0, 1, 0, 0],
    'completed during startup repair' => [true, 1, 1, 0, 0],
    'completed after transient failure' => [true, 4, 5, 2, 0],
    'slow installation' => [true, 124, 125, 120, 2],
]);

test('heal leaves a running browser install alone unless forced', function (bool $adminReady, bool $force, bool $expectRepairs, bool $expectMarker): void {
    $directory = sys_get_temp_dir() . '/lifna-heal-install-' . bin2hex(random_bytes(6));
    File::ensureDirectoryExists($directory . '/html/vendor/bin');
    File::ensureDirectoryExists($directory . '/bin');
    touch($directory . '/html/.lifna-install-pending');

    File::put($directory . '/bin/sudo', "#!/usr/bin/env bash\n[ \"\$1\" = \"-u\" ] && shift 2\nexec \"\$@\"\n");
    File::put($directory . '/html/vendor/bin/drush', <<<'SH'
#!/usr/bin/env bash
case "$*" in
  "status --field=bootstrap") echo "Successful" ;;
  *placeholder-for-uid-1*) echo "$ADMIN_READY" ;;
  *) echo "$*" >> "$FIXTURE/repairs" ;;
esac
SH);
    chmod($directory . '/bin/sudo', 0755);
    chmod($directory . '/html/vendor/bin/drush', 0755);

    $script = str_replace(
        ['/var/www/html', '/var/log/lifna-heal.log'],
        [$directory . '/html', $directory . '/heal.log'],
        file_get_contents(base_path('docker/drupal-runner/lifna-heal.sh')),
    );
    File::put($directory . '/heal.sh', $script);

    try {
        $process = new Process(array_filter(['bash', $directory . '/heal.sh', $force ? '--force' : null]), null, [
            'PATH' => $directory . '/bin:' . getenv('PATH'),
            'FIXTURE' => $directory,
            'ADMIN_READY' => $adminReady ? '1' : '0',
        ]);
        $process->setTimeout(20)->run();

        expect(file_exists($directory . '/repairs'))->toBe($expectRepairs)
            ->and(file_exists($directory . '/html/.lifna-install-pending'))->toBe($expectMarker);
    } finally {
        File::deleteDirectory($directory);
    }
})->with([
    'installer still running' => [false, false, false, true],
    'installer still running, forced pass' => [false, true, true, true],
    'installer finished' => [true, false, true, false],
]);

test('a runner refresh start skips the repair pass, and a stale marker does not', function (bool $fresh, int $expectedPasses): void {
    $directory = sys_get_temp_dir() . '/lifna-refresh-' . bin2hex(random_bytes(6));
    File::ensureDirectoryExists($directory . '/vendor/bin');
    File::ensureDirectoryExists($directory . '/web/sites/default');
    touch($directory . '/vendor/bin/drush');
    touch($directory . '/web/sites/default/settings.php');
    touch($directory . '/.lifna-runner-refresh', $fresh ? time() : time() - 7200);

    $entrypoint = file_get_contents(base_path('docker/drupal-runner/entrypoint.sh'));
    $start = strpos($entrypoint, 'if [ -f /var/www/html/vendor/bin/drush ]');
    $script = substr($entrypoint, $start, strpos($entrypoint, 'exec "$@"', $start) - $start);
    $script = str_replace(['/var/www/html', '/usr/local/bin/lifna-heal', ') &'], [$directory, 'heal', ')'], $script);

    try {
        $process = new Process(['bash', '-c', "heal() { echo \"pass \$*\" >> \"\$FIXTURE/passes\"; }\n" . $script], null, ['FIXTURE' => $directory, 'DRUPAL_DOCROOT' => $directory . '/web']);
        $process->setTimeout(10)->mustRun();

        $passes = file_exists($directory . '/passes') ? file($directory . '/passes', FILE_IGNORE_NEW_LINES) : [];
        expect($passes)->toHaveCount($expectedPasses)
            // The Pod removes the marker itself once the refresh commits or rolls back.
            ->and(file_exists($directory . '/.lifna-runner-refresh'))->toBeTrue();
    } finally {
        File::deleteDirectory($directory);
    }
})->with([
    'during a refresh' => [true, 0],
    'leftover marker' => [false, 1],
]);
