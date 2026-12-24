<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Minishlink\WebPush\VAPID;

class GeneratePushKeysCommand extends Command
{
    protected $signature = 'lifna:push-keys';

    protected $description = 'Print a new VAPID key pair for push notifications. Nothing is saved.';

    public function handle(): int
    {
        $keys = VAPID::createVapidKeys();
        $this->line("VAPID_PUBLIC_KEY={$keys['publicKey']}");
        $this->line("VAPID_PRIVATE_KEY={$keys['privateKey']}");
        $this->newLine();
        $this->comment('Add both to this environment\'s secrets, with VAPID_SUBJECT. Use a different pair for each environment.');
        $this->comment('Replacing a pair that is in use stops every device until its owner next opens Lifna.');

        return self::SUCCESS;
    }
}
