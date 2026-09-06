<?php

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

test('runner stops polling completed installs and retries pending installs', function (bool $pending, int $completeOn, int $expectedPasses, int $fastSleeps, int $slowSleeps): void {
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
    echo pass >> "$FIXTURE/passes"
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
            ->and(file_exists($directory . '/.lifna-install-pending'))->toBeFalse();
    } finally {
        File::deleteDirectory($directory);
    }
})->with([
    'established installation' => [false, 0, 1, 0, 0],
    'completed during startup repair' => [true, 1, 1, 0, 0],
    'completed after transient failure' => [true, 4, 4, 2, 0],
    'slow installation' => [true, 124, 124, 120, 2],
]);
