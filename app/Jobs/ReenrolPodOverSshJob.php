<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Server;
use App\Services\Infrastructure\PodSshReenrolment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ReenrolPodOverSshJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // The installer isn't safe to run twice at once, and a second run would void the first one's token.
    public int $tries = 1;

    public int $timeout = 1000;

    public function __construct(private readonly Server $server) {}

    public function handle(PodSshReenrolment $reenrolment): void
    {
        $reenrolment->run($this->server);
    }
}
