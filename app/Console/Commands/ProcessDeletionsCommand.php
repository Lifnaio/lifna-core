<?php

namespace App\Console\Commands;

use App\Jobs\ProcessDeletionJob;
use App\Models\DeletionRequest;
use App\Services\DeletionService;
use Illuminate\Console\Command;

class ProcessDeletionsCommand extends Command
{
    protected $signature = 'lifna:process-deletions {--waiting : Only try deletions again that a server or a provider held up}';

    protected $description = 'Process scheduled deletion requests after retention period';

    public function handle(DeletionService $deletions): int
    {
        if ($this->option('waiting')) {
            $this->info("Queued {$deletions->retryWaiting()} waiting deletion(s).");

            return self::SUCCESS;
        }

        $requests = DeletionRequest::where('status', 'pending')
            ->whereNull('waiting_reason')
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
