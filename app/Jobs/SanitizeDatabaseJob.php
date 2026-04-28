<?php

namespace App\Jobs;

use App\Models\Action;
use App\Models\Environment;
use App\Services\DatabaseSanitizerService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class SanitizeDatabaseJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(
        private readonly Environment $env,
        private readonly ?int $actionId = null,
    ) {}

    public function handle(DatabaseSanitizerService $sanitizer): void
    {
        $action = $this->actionId ? Action::find($this->actionId) : null;
        $action?->update(['status' => 'running', 'started_at' => $action->started_at ?? now()]);

        try {
            $action?->progress(20, "Sanitizing database on {$this->env->name}...");
            $result = $sanitizer->sanitize($this->env);

            $action?->update(['log' => ($action->log ?? '') . $result['output']]);

            if (! $result['success']) {
                $action?->fail($result['output']);

                return;
            }

            $action?->succeed("Sanitized {$this->env->name}: {$result['applied']} rule(s) applied, {$result['skipped']} skipped.");
        } catch (\Throwable $e) {
            Log::error('Sanitize failed', ['env_id' => $this->env->id, 'error' => $e->getMessage()]);
            $action?->fail('Sanitize error: ' . $e->getMessage());
        }
    }
}
