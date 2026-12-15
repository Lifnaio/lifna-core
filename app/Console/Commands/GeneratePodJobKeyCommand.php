<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\PodJobSigner;
use Illuminate\Console\Command;

class GeneratePodJobKeyCommand extends Command
{
    protected $signature = 'lifna:pod-job-key';

    protected $description = 'Generate the Ed25519 key that signs jobs sent to Pods';

    public function handle(): int
    {
        $pair = PodJobSigner::generateKeyPair();
        $this->line('Add to the environment (keep secret; Pods pin the public half when they enrol):');
        $this->line('LIFNA_POD_JOB_SIGNING_KEY=' . $pair['secret']);
        $this->newLine();
        $this->line("Public key ({$pair['key_id']}): {$pair['public']}");

        return self::SUCCESS;
    }
}
