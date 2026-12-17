<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Action;
use App\Models\Environment;
use App\Models\Server;
use App\Services\EnvironmentMoveService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class MoveEnvironmentJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // A retry would start a second move over the first one's half-made copy.
    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(
        private readonly Environment $environment,
        private readonly Server $target,
        private readonly ?int $actionId = null,
        private readonly bool $force = false,
    ) {}

    public function handle(EnvironmentMoveService $moves): void
    {
        $action = $this->actionId !== null ? Action::find($this->actionId) : null;
        $moves->move($this->environment, $this->target, $action, $this->force);
    }

    public function failed(?\Throwable $e): void
    {
        $action = $this->actionId !== null ? Action::find($this->actionId) : null;
        $env = $this->environment->fresh();
        if ($action instanceof Action && $env instanceof Environment) {
            app(EnvironmentMoveService::class)->recover($env, $action, $e?->getMessage() ?? 'The move stopped before it finished.');
        }
    }
}
