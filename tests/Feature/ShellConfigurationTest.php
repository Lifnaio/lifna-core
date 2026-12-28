<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

test('shell URL defaults to the app WebSocket endpoint', function (): void {
    $script = 'require "vendor/autoload.php"; new Illuminate\Foundation\Application(getcwd()); $config = require "config/lifna.php"; echo $config["shell"]["broker_ws_url"];';
    $process = new Process([PHP_BINARY, '-r', $script], base_path(), [
        'APP_URL' => 'https://app.example.com/',
        'LIFNA_SHELL_WS_URL' => false,
    ]);
    $process->mustRun();
    expect($process->getOutput())->toBe('wss://app.example.com/shell');

    $process->setEnv(['APP_URL' => 'https://app.example.com/', 'LIFNA_SHELL_WS_URL' => 'wss://shell.example.com']);
    $process->mustRun();
    expect($process->getOutput())->toBe('wss://shell.example.com');
});

test('env sync repairs only legacy production shell endpoints', function (string $environment, string $url, string $expected): void {
    $example = tempnam(sys_get_temp_dir(), 'lifna-shell-example-');
    $target = tempnam(sys_get_temp_dir(), 'lifna-shell-target-');
    file_put_contents($example, "LIFNA_SHELL_WS_URL=wss://app.lifna.io/shell\n");
    file_put_contents($target, "APP_ENV={$environment}\nAPP_URL=https://app.example.com/\nLIFNA_SHELL_WS_URL={$url}\n");

    try {
        $process = new Process(['bash', base_path('scripts/sync-env-defaults.sh'), $example, $target]);
        $process->mustRun();
        expect(file_get_contents($target))->toContain("LIFNA_SHELL_WS_URL={$expected}\n");
        $firstRun = file_get_contents($target);
        $process->mustRun();
        expect(file_get_contents($target))->toBe($firstRun);
    } finally {
        unlink($example);
        unlink($target);
    }
})->with([
    ['production', 'ws://localhost:9223', 'wss://app.example.com/shell'],
    ['production', '"ws://localhost:9223/"', 'wss://app.example.com/shell'],
    ['production', 'ws://127.0.0.1:9223', 'wss://app.example.com/shell'],
    ['production', 'wss://custom.example.com/terminal', 'wss://custom.example.com/terminal'],
    ['local', 'ws://localhost:9223', 'ws://localhost:9223'],
]);
