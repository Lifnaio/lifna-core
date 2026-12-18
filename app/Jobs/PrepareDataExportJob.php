<?php

namespace App\Jobs;

use App\Models\DataExportRequest;
use App\Services\DataExportService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class PrepareDataExportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 1800;

    public function __construct(public readonly int $exportId) {}

    public function handle(DataExportService $service): void
    {
        $export = DataExportRequest::find($this->exportId);
        if ($export) {
            $service->runExport($export);
        }
    }

    public function failed(\Throwable $exception): void
    {
        $export = DataExportRequest::find($this->exportId);
        if ($export && in_array($export->status, ['pending', 'processing'], true)) {
            app(DataExportService::class)->cleanupIncomplete($export);
        }
        DataExportRequest::whereKey($this->exportId)
            ->whereIn('status', ['pending', 'processing'])
            ->update(['status' => 'failed', 'stage' => 'failed', 'failure_reason' => 'The export stopped unexpectedly. Try again, and contact support if it keeps failing.']);
    }
}
