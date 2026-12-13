<?php

namespace App\Console\Commands;

use App\Models\Server;
use App\Services\PodEnrolmentService;
use Illuminate\Console\Command;

class RevokePodCommand extends Command
{
    protected $signature = 'lifna:pod-revoke {slug : Server slug}';

    protected $description = 'Revoke a Pod so Core rejects its requests; its sites keep serving';

    public function handle(PodEnrolmentService $enrolment): int
    {
        $server = Server::where('slug', $this->argument('slug'))->first();
        if (! $server instanceof Server || $server->isLocal()) {
            $this->error('No Pod server with that slug.');

            return self::FAILURE;
        }

        $enrolment->revoke($server);
        $this->info("Revoked {$server->slug}. Register a new server to enrol this host again.");

        return self::SUCCESS;
    }
}
