<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\EnsureTenantCertificatesJob;
use App\Services\TenantCertificateService;
use Illuminate\Console\Command;

class EnsureTenantCertificatesCommand extends Command
{
    protected $signature = 'lifna:ensure-certificates {--dispatch : Queue the certificate check instead of running inline}';

    protected $description = 'Regenerate tenant routes and warm HTTPS hosts so Traefik issues or renews certificates';

    public function handle(TenantCertificateService $certificates): int
    {
        if ($this->option('dispatch')) {
            EnsureTenantCertificatesJob::dispatch()->onQueue('default');
            $this->info('Tenant certificate check queued.');

            return self::SUCCESS;
        }

        $results = $certificates->ensureAll();
        $ok = collect($results)->filter()->count();
        $failed = count($results) - $ok;

        $this->info('Checked ' . count($results) . " HTTPS host(s); {$failed} failed.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
