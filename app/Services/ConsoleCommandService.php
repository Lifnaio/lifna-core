<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ConsoleCommandRefusedException;
use App\Jobs\RunConsoleCommandJob;
use App\Models\Action;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;

/**
 * Runs one command at a time in an environment's own container. Unlike the live console it needs no
 * shell broker beside the containers, so it is the console for sites on Pods.
 */
class ConsoleCommandService
{
    public const string ACTION_TYPE = 'console_command';

    public const int MAX_COMMAND_LENGTH = 4000;

    private const int OUTPUT_CAP_BYTES = 200_000;

    // Long enough to outlast the wait in the queue and the command itself, so the page can still fetch the output.
    private const int KEEP_MINUTES = 60;

    public function __construct(
        private readonly SiteProvisioningService $provisioner,
        private readonly ActionRecorder $recorder,
        private readonly LogRedactor $redactor,
        private readonly OperationHeartbeat $heartbeat,
        private readonly QueueBacklog $backlog,
    ) {}

    /**
     * Callers must have authorised SitePolicy::update first: a command can read and change everything in the container.
     *
     * @throws ConsoleCommandRefusedException
     */
    public function start(User $user, Environment $env, string $command): Action
    {
        if (blank($env->server_path)) {
            throw new ConsoleCommandRefusedException($env->label() . ' is not set up yet.');
        }
        if ($env->status !== 'active') {
            throw new ConsoleCommandRefusedException($env->label() . ' is busy or offline. Try again when it is live.');
        }

        // The lock stops two quick clicks from both passing the check.
        $lock = Cache::lock("console-command-start:{$env->id}", 10);
        $lock->block(5);
        try {
            if ($env->actions()->where('type', self::ACTION_TYPE)->whereIn('status', ['pending', 'running'])->exists()) {
                throw new ConsoleCommandRefusedException('Another command is still running on ' . $env->label() . '. Wait for it to finish.');
            }

            $site = Site::query()->findOrFail($env->site_id);
            $action = $this->recorder->start(self::ACTION_TYPE, $site, $env, $user, 'Command: ' . $this->redactor->redact($command));
            $action->update(['status' => 'pending']);
            $this->remember($action, ['command' => $command]);
            RunConsoleCommandJob::dispatch($action->id)->onQueue('provisioning')->afterCommit();

            return $action;
        } finally {
            $lock->release();
        }
    }

    public function run(Action $action): void
    {
        // Cancelled while it waited in the queue.
        if ($action->status !== 'pending') {
            return;
        }
        $env = $action->environment;
        $command = $this->recall($action)['command'] ?? null;
        if (! $env instanceof Environment || $env->status !== 'active' || ! is_string($command)) {
            $this->finish($action, false, 'The command did not run, because the environment changed while it was waiting. Run it again.', null);

            return;
        }

        $action->update(['status' => 'running', 'started_at' => now()]);
        try {
            $result = $this->heartbeat->during($action, fn (): array => $this->provisioner->runDeployCommand($env, $command));
        } catch (\Throwable $e) {
            Log::warning('Console command could not run', ['action' => $action->id, 'error' => $e->getMessage()]);
            $result = ['success' => false, 'output' => $e->getMessage(), 'exit_code' => null];
        }
        $this->finish($action, $result['success'], $result['output'], $result['exit_code']);
    }

    public function interrupted(Action $action): void
    {
        $this->finish($action, false, 'The command was interrupted before it finished. It may have done part of its work.', null);
    }

    /** @return array{status: string, waiting_for: string|null, running: bool, success: bool, output: string, truncated: bool, exit_code: int|null, duration_seconds: int|null} */
    public function result(Action $action): array
    {
        $stored = $this->recall($action);

        return [
            'status' => $action->status,
            'waiting_for' => $this->backlog->note($action),
            'running' => $action->isRunning(),
            'success' => $action->status === 'success',
            'output' => is_string($stored['output'] ?? null) ? $stored['output'] : ($action->isRunning() ? '' : (string) $action->message),
            'truncated' => ($stored['truncated'] ?? false) === true,
            'exit_code' => is_int($stored['exit_code'] ?? null) ? $stored['exit_code'] : null,
            'duration_seconds' => $action->duration_seconds,
        ];
    }

    private function finish(Action $action, bool $success, string $output, ?int $exitCode): void
    {
        if (! $action->refresh()->isRunning()) {
            return;
        }
        $kept = mb_strcut(mb_scrub($output, 'UTF-8'), 0, self::OUTPUT_CAP_BYTES, 'UTF-8');
        $this->remember($action, ['output' => $kept, 'truncated' => strlen($output) > self::OUTPUT_CAP_BYTES, 'exit_code' => $exitCode]);

        // The output can hold the site's personal data, so the lasting record says only what ran and how it ended.
        $command = str((string) $action->message)->after('Command: ')->limit(200)->toString();
        if ($success) {
            $action->succeed($command);
        } else {
            $action->fail($command . ($exitCode === null ? ' (did not finish)' : " (exit code {$exitCode})"));
        }
    }

    /** @param  array<string, mixed>  $data */
    private function remember(Action $action, array $data): void
    {
        Cache::put($this->key($action), Crypt::encryptString(json_encode($data, JSON_THROW_ON_ERROR)), now()->addMinutes(self::KEEP_MINUTES));
    }

    /** @return array<string, mixed> */
    private function recall(Action $action): array
    {
        $stored = Cache::get($this->key($action));
        $data = is_string($stored) ? json_decode(Crypt::decryptString($stored), true) : null;

        return is_array($data) ? $data : [];
    }

    private function key(Action $action): string
    {
        return "console-command:{$action->id}";
    }
}
