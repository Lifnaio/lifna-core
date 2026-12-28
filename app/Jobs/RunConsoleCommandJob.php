<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Action;
use App\Services\ConsoleCommandService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class RunConsoleCommandJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // A command may not be safe to repeat, so it is never retried.
    public int $tries = 1;

    // The provisioner gives a command 15 minutes, plus the time a Pod takes to pick it up.
    public int $timeout = 1020;

    public bool $failOnTimeout = true;

    public function __construct(public readonly int $actionId) {}

    public function handle(ConsoleCommandService $console): void
    {
        $action = Action::find($this->actionId);
        if ($action instanceof Action) {
            $console->run($action);
        }
    }

    public function failed(?\Throwable $e): void
    {
        $action = Action::find($this->actionId);
        if ($action instanceof Action) {
            app(ConsoleCommandService::class)->interrupted($action);
        }
    }
}
