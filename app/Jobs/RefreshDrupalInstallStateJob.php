<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Environment;
use App\Services\EnvironmentService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class RefreshDrupalInstallStateJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 180;

    public int $uniqueFor = 300;

    public function __construct(public readonly Environment $environment) {}

    public function uniqueId(): string
    {
        return (string) $this->environment->id;
    }

    public function handle(EnvironmentService $environments): void
    {
        $env = $this->environment->fresh();
        if (! $env instanceof Environment || $env->status !== 'active' || $env->drupal_installed_at !== null) {
            return;
        }

        $environments->performHealthCheck($env);
    }
}
