<?php

namespace App\Console\Commands;

use App\Models\Agency;
use App\Services\PodEnrolmentService;
use Illuminate\Console\Command;

class RegisterPodCommand extends Command
{
    protected $signature = 'lifna:pod-register {name : Display name for the server} {--pool=shared : production, preview, build, shared or dedicated} {--agency= : Owning agency id for a customer Pod} {--provider=manual : manual or hetzner}';

    protected $description = 'Register a Pod server and print a one-time enrolment token';

    public function handle(PodEnrolmentService $enrolment): int
    {
        $agencyId = $this->option('agency');
        if ($agencyId !== null && ! Agency::whereKey((int) $agencyId)->exists()) {
            $this->error("Agency {$agencyId} does not exist.");

            return self::FAILURE;
        }

        try {
            $server = $enrolment->register((string) $this->argument('name'), (string) $this->option('pool'), $agencyId !== null ? (int) $agencyId : null, (string) $this->option('provider'));
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $token = $enrolment->issueToken($server);
        $this->info("Registered {$server->slug} (id {$server->id}). This token works once and expires in " . config()->integer('lifna.pod.enrolment_token_ttl_minutes') . ' minutes:');
        $this->line($token);

        return self::SUCCESS;
    }
}
