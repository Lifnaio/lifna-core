<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Environment;
use App\Services\LifnaManagedCron;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Lifna's own Drupal cron run for one environment. Unique, so a slow run is never joined by a second one. */
class RunDrupalCronJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    // Longer than the Pod job a run waits for (360 seconds).
    public int $timeout = 600;

    // Outlasts a backup window ahead of it in the queue. A finished or failed job lets go sooner.
    public int $uniqueFor = 7200;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public readonly Environment $environment) {}

    public function uniqueId(): string
    {
        return (string) $this->environment->id;
    }

    public function handle(LifnaManagedCron $cron): void
    {
        $env = $this->environment->fresh();
        // The environment may have been paused, or given its own cron job, while this waited.
        if ($env instanceof Environment && $cron->skipReason($env) === null) {
            $cron->run($env);
        }
    }
}
