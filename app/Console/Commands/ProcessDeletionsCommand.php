<?php

namespace App\Console\Commands;

use App\Jobs\ProcessDeletionJob;
use App\Models\DeletionRequest;
use Illuminate\Console\Command;

class ProcessDeletionsCommand extends Command
{
    protected $signature = 'lifna:process-deletions';

    protected $description = 'Process scheduled deletion requests after retention period';

    public function handle(): int
    {
        $requests = DeletionRequest::where('status', 'pending')
            ->where('scheduled_for', '<=', now())
            ->get();

        $count = 0;
        foreach ($requests as $request) {
            ProcessDeletionJob::dispatch($request)->onQueue('deletions');
            $count++;
            $this->line("Queued deletion request ID: {$request->id} (type: {$request->type})");
        }

        $this->info("Queued {$count} deletion job(s).");

        return self::SUCCESS;
    }
}
