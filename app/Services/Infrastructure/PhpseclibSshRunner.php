<?php

declare(strict_types=1);

namespace App\Services\Infrastructure;

use phpseclib3\Crypt\PublicKeyLoader;
use phpseclib3\Net\SSH2;

class PhpseclibSshRunner implements SshRunner
{
    public function run(string $host, string $privateKey, string $command, int $timeoutSeconds, ?string $expectedHostKey = null): array
    {
        $ssh = new SSH2($host, 22, 15);
        $hostKey = $ssh->getServerPublicHostKey();
        if (! is_string($hostKey)) {
            throw new ServerProviderException("Could not reach {$host} on port 22.");
        }
        $blob = base64_decode(explode(' ', $hostKey)[1] ?? '', true) ?: '';
        $fingerprint = 'SHA256:' . rtrim(base64_encode(hash('sha256', $blob, true)), '=');
        if ($expectedHostKey !== null && ! hash_equals($expectedHostKey, $fingerprint)) {
            $ssh->disconnect();
            throw new ServerProviderException("{$host} answered with SSH host key {$fingerprint}, not the {$expectedHostKey} Lifna saw before, so Lifna did not log in.");
        }

        $key = PublicKeyLoader::load($privateKey);
        if (! $key instanceof \phpseclib3\Crypt\Common\PrivateKey || ! $ssh->login('root', $key)) {
            throw new ServerProviderException("{$host} refused Lifna's SSH key.");
        }
        $ssh->setTimeout($timeoutSeconds);
        $output = (string) $ssh->exec($command);
        $exit = $ssh->isTimeout() ? 124 : (int) $ssh->getExitStatus();
        $ssh->disconnect();

        return ['exit' => $exit, 'output' => $output, 'host_key' => $fingerprint];
    }
}
