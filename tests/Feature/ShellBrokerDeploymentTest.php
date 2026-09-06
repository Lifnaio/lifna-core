<?php

use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

test('production stack adds the socket group and verifies broker access', function (bool $failCheck): void {
    if (! file_exists('/var/run/docker.sock')) {
        $this->markTestSkipped('Requires the Docker socket available in DDEV and the deployment CI runner.');
    }

    $directory = sys_get_temp_dir() . '/lifna-broker-' . bin2hex(random_bytes(6));
    mkdir($directory);
    file_put_contents($directory . '/stat', "#!/bin/bash\nprintf '2375\\n'\n");
    file_put_contents($directory . '/docker', <<<'BASH'
#!/bin/bash
printf '%s\n' "$@" >> "$BROKER_TEST_LOG"
for argument in "$@"; do
    if [ -f "$argument" ] && grep -q group_add "$argument"; then
        cat "$argument" >> "$BROKER_TEST_LOG"
        printf '%s' "$argument" > "$BROKER_TEST_OVERRIDE"
    fi
done
if [[ " $* " == *" exec -T shell-broker docker version "* ]]; then
    cat > "$BROKER_TEST_STDIN"
    exit "$BROKER_TEST_CHECK_STATUS"
fi
BASH);
    chmod($directory . '/stat', 0755);
    chmod($directory . '/docker', 0755);

    try {
        $process = new Process(['bash', '-se'], base_path(), [
            'PATH' => $directory . ':' . getenv('PATH'),
            'BROKER_TEST_STDIN' => $directory . '/consumed-input',
            'BROKER_TEST_LOG' => $directory . '/calls',
            'BROKER_TEST_OVERRIDE' => $directory . '/override',
            'BROKER_TEST_CHECK_STATUS' => $failCheck ? '1' : '0',
        ]);
        $process->setInput('bash ' . escapeshellarg(base_path('scripts/start-production-stack.sh')) . " shell-broker\n"
            . str_repeat("# remaining deployment commands\n", 2000)
            . "printf 'deployment-complete\\n'\n");
        $process->run();
        expect($process->getExitCode())->toBe($failCheck ? 1 : 0);
        expect(file_get_contents($directory . '/consumed-input'))->toBe('');
        if (! $failCheck) {
            expect($process->getOutput())->toContain('deployment-complete');
        }
        $calls = file_get_contents($directory . '/calls');
        expect($calls)->toContain("group_add:\n      - \"2375\"")
            ->toContain("up\n-d\n--build\nshell-broker")
            ->toContain("exec\n-T\nshell-broker\ndocker\nversion");
        expect(file_exists(file_get_contents($directory . '/override')))->toBeFalse();
    } finally {
        File::deleteDirectory($directory);
    }
})->with([false, true]);
