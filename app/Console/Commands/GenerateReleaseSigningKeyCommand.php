<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ReleaseSigner;
use Illuminate\Console\Command;

class GenerateReleaseSigningKeyCommand extends Command
{
    protected $signature = 'lifna:release-signing-key';

    protected $description = 'Generate an Ed25519 key pair for signing release artifacts';

    public function handle(): int
    {
        $pair = ReleaseSigner::generateKeyPair();

        $this->line('Add to the environment (keep secret):');
        $this->line('LIFNA_RELEASE_SIGNING_KEY=' . $pair['secret']);
        $this->newLine();
        $this->line('Keep this public key. When you later rotate away from this key, add it to LIFNA_RELEASE_PREVIOUS_PUBLIC_KEYS so older releases still verify:');
        $this->line($pair['key_id'] . ':' . $pair['public']);

        return self::SUCCESS;
    }
}
