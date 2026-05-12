<?php

namespace App\Jobs;

use App\Models\Environment;
use App\Services\TenantCertificateService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class EnsureTenantCertificatesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(private readonly ?int $environmentId = null) {}

    public function handle(TenantCertificateService $certificates): void
    {
        if ($this->environmentId) {
            $env = Environment::with('site')->find($this->environmentId);
            if ($env) {
                $certificates->ensureEnvironment($env);
            }

            return;
        }

        $certificates->ensureAll();
    }
}
