<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ApiKeyExpiryService;
use Illuminate\Console\Command;

class CheckApiKeyExpiryCommand extends Command
{
    protected $signature = 'lifna:check-api-key-expiry';

    protected $description = 'Email admins 30, 7 and 1 days before a platform API key expires, and daily once it has';

    public function handle(ApiKeyExpiryService $expiry): int
    {
        $sent = $expiry->checkAll();
        $this->info("Sent {$sent} API key expiry reminder(s).");

        return self::SUCCESS;
    }
}
