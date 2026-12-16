<?php

declare(strict_types=1);

namespace App\Services\Infrastructure;

interface SshRunner
{
    /**
     * Runs one command as root and returns its exit code, combined output and the host key's SHA-256 fingerprint.
     *
     * @return array{exit: int, output: string, host_key: string}
     */
    public function run(string $host, string $privateKey, string $command, int $timeoutSeconds): array;
}
