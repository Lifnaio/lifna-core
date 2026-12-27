<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\DataTransferRefused;
use App\Exceptions\ServerExecutionUnavailableException;
use App\Http\Controllers\Api\Concerns\AuthorisesLocalAccessTokens;
use App\Http\Controllers\Controller;
use App\Models\DataExportRequest;
use App\Models\Environment;
use App\Models\LocalAccessToken;
use App\Models\Site;
use App\Services\ActionRecorder;
use App\Services\DataExportService;
use App\Services\DataTransferService;
use App\Services\LocalAccessTokenService;
use App\Services\SiteProvisioningService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\Process\Process;

class DdevEnvironmentController extends Controller
{
    use AuthorisesLocalAccessTokens;

    public function __construct(
        private readonly LocalAccessTokenService $tokens,
        private readonly DataExportService $exports,
        private readonly SiteProvisioningService $provisioner,
        private readonly ActionRecorder $recorder,
        private readonly DataTransferService $transfers,
    ) {}

    public function status(Request $request, string $siteSlug, string $envSlug): JsonResponse
    {
        [$site, $env, $token] = $this->authorise($request, $siteSlug, $envSlug, LocalAccessTokenService::ABILITY_PULL);
        $this->recordDdevAccess($request, $site, $env, $token, 'status')->succeed('Done.');

        return response()->json($this->environmentPayload($site, $env, $token));
    }

    public function pullDatabase(Request $request, string $siteSlug, string $envSlug): BinaryFileResponse|JsonResponse|RedirectResponse|\Symfony\Component\HttpFoundation\StreamedResponse
    {
        [$site, $env, $token, $user] = $this->authorise($request, $siteSlug, $envSlug, LocalAccessTokenService::ABILITY_PULL);

        if (! $site->usesMariadb()) {
            return response()->json([
                'message' => 'DDEV provider database sync requires a MariaDB-backed Lifna environment.',
            ], 409);
        }

        if (($copy = $this->copyOnPod($request, $env, $token, 'db')) !== null) {
            return $copy;
        }

        $export = $this->exports->createExport($user, $site, $env, 'site_db', false);
        if (! $export->isReady()) {
            return $this->exportFailure($env, $export, 'Database export could not be prepared.');
        }

        $this->recordDdevAccess($request, $site, $env, $token, 'pull_database', $export->file_size)
            ->succeed('Done.');

        return $this->exports->getDownloadResponse($export);
    }

    public function pullFiles(Request $request, string $siteSlug, string $envSlug): BinaryFileResponse|JsonResponse|RedirectResponse|\Symfony\Component\HttpFoundation\StreamedResponse
    {
        [$site, $env, $token, $user] = $this->authorise($request, $siteSlug, $envSlug, LocalAccessTokenService::ABILITY_PULL);

        if (($copy = $this->copyOnPod($request, $env, $token, 'files')) !== null) {
            return $copy;
        }

        $export = $this->exports->createExport($user, $site, $env, 'site_files', false);
        if (! $export->isReady()) {
            return $this->exportFailure($env, $export, 'Files export could not be prepared.');
        }

        $this->recordDdevAccess($request, $site, $env, $token, 'pull_files', $export->file_size)
            ->succeed('Done.');

        return $this->exports->getDownloadResponse($export);
    }

    public function pushDatabase(Request $request, string $siteSlug, string $envSlug): JsonResponse
    {
        [$site, $env, $token] = $this->authorise($request, $siteSlug, $envSlug, LocalAccessTokenService::ABILITY_PUSH);
        $this->refusePushToPod($env);

        if (! $site->usesMariadb()) {
            return response()->json([
                'message' => 'DDEV provider database sync requires a MariaDB-backed Lifna environment.',
            ], 409);
        }

        $validated = $request->validate([
            'database' => ['required', 'file', 'max:1048576'],
        ]);

        $path = $validated['database']->storeAs('ddev-uploads', Str::uuid() . '.sql.gz');
        $action = $this->recordDdevAccess($request, $site, $env, $token, 'push_database', $validated['database']->getSize(), 'sync');

        try {
            $result = $this->provisioner->restoreDatabase($env, Storage::path($path));

            if (! $result['success']) {
                $action->fail($result['output'] ?: 'Database restore failed.');

                return response()->json([
                    'message' => 'Database restore failed.',
                    'output' => $result['output'],
                ], 422);
            }

            $env->update(['status' => 'active', 'health_message' => null]);
            $finalize = $this->finalizeDatabaseRestore($env);
            if (! $finalize['success']) {
                $action->fail($finalize['output'] ?: 'Database restore completed, but Drupal could not bootstrap.');

                return response()->json([
                    'message' => 'Database restore completed, but Drupal could not bootstrap.',
                    'output' => $finalize['output'],
                ], 422);
            }

            $action->succeed('Database restored from DDEV.');

            return response()->json([
                'ok' => true,
                'message' => 'Database restored from DDEV.',
                'environment' => $this->environmentPayload($site, $env->refresh(), $token)['environment'],
            ]);
        } finally {
            Storage::delete($path);
        }
    }

    public function pushDatabaseChunk(Request $request, string $siteSlug, string $envSlug): JsonResponse
    {
        [$site, $env] = $this->authorise($request, $siteSlug, $envSlug, LocalAccessTokenService::ABILITY_PUSH);
        $this->refusePushToPod($env);

        if (! $site->usesMariadb()) {
            return response()->json([
                'message' => 'DDEV provider database sync requires a MariaDB-backed Lifna environment.',
            ], 409);
        }

        $validated = $request->validate([
            'upload_id' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{16,80}$/'],
            'chunk_index' => ['required', 'integer', 'min:0'],
            'chunk_total' => ['required', 'integer', 'min:1', 'max:10000'],
            'database_chunk' => ['required', 'file', 'max:65536'],
        ]);

        if ((int) $validated['chunk_index'] >= (int) $validated['chunk_total']) {
            return response()->json(['message' => 'Invalid database chunk index.'], 422);
        }

        $directory = $this->databaseChunkDirectory($site, $env, (string) $validated['upload_id']);
        Storage::makeDirectory($directory);

        $validated['database_chunk']->storeAs(
            $directory,
            sprintf('%06d.part', (int) $validated['chunk_index']),
        );

        return response()->json([
            'ok' => true,
            'upload_id' => $validated['upload_id'],
            'chunk_index' => (int) $validated['chunk_index'],
            'chunk_total' => (int) $validated['chunk_total'],
        ]);
    }

    public function completeDatabasePush(Request $request, string $siteSlug, string $envSlug): JsonResponse
    {
        [$site, $env, $token] = $this->authorise($request, $siteSlug, $envSlug, LocalAccessTokenService::ABILITY_PUSH);
        $this->refusePushToPod($env);

        if (! $site->usesMariadb()) {
            return response()->json([
                'message' => 'DDEV provider database sync requires a MariaDB-backed Lifna environment.',
            ], 409);
        }

        $validated = $request->validate([
            'upload_id' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{16,80}$/'],
            'chunk_total' => ['required', 'integer', 'min:1', 'max:10000'],
            'size' => ['nullable', 'integer', 'min:0'],
        ]);

        $directory = $this->databaseChunkDirectory($site, $env, (string) $validated['upload_id']);
        $assembledPath = $directory . '/database.sql.gz';

        try {
            $this->assembleDatabaseChunks($directory, (int) $validated['chunk_total'], $assembledPath);
            $bytes = Storage::size($assembledPath);
            $action = $this->recordDdevAccess($request, $site, $env, $token, 'push_database', $bytes, 'sync');

            $result = $this->provisioner->restoreDatabase($env, Storage::path($assembledPath));

            if (! $result['success']) {
                $action->fail($result['output'] ?: 'Database restore failed.');

                return response()->json([
                    'message' => 'Database restore failed.',
                    'output' => $result['output'],
                ], 422);
            }

            $env->update(['status' => 'active', 'health_message' => null]);
            $finalize = $this->finalizeDatabaseRestore($env);
            if (! $finalize['success']) {
                $action->fail($finalize['output'] ?: 'Database restore completed, but Drupal could not bootstrap.');

                return response()->json([
                    'message' => 'Database restore completed, but Drupal could not bootstrap.',
                    'output' => $finalize['output'],
                ], 422);
            }

            $action->succeed('Database restored from DDEV.');

            return response()->json([
                'ok' => true,
                'message' => 'Database restored from DDEV.',
                'environment' => $this->environmentPayload($site, $env->refresh(), $token)['environment'],
            ]);
        } finally {
            Storage::deleteDirectory($directory);
        }
    }

    public function pushFiles(Request $request, string $siteSlug, string $envSlug): JsonResponse
    {
        [$site, $env, $token] = $this->authorise($request, $siteSlug, $envSlug, LocalAccessTokenService::ABILITY_PUSH);
        $this->refusePushToPod($env);

        $validated = $request->validate([
            'files' => ['required', 'file', 'max:5242880'],
        ]);

        $path = $validated['files']->storeAs('ddev-uploads', Str::uuid() . '.tar.gz');
        $action = $this->recordDdevAccess($request, $site, $env, $token, 'push_files', $validated['files']->getSize(), 'sync');

        try {
            $tarError = $this->unsafeTarPathMessage(Storage::path($path));
            if ($tarError !== null) {
                $action->fail($tarError);

                return response()->json(['message' => $tarError], 422);
            }

            $result = $this->provisioner->restoreFiles($env, Storage::path($path));

            if (! $result['success']) {
                $action->fail($result['output'] ?: 'Files restore failed.');

                return response()->json([
                    'message' => 'Files restore failed.',
                    'output' => $result['output'],
                ], 422);
            }

            $env->update(['status' => 'active', 'health_message' => null]);
            $action->succeed('Files restored from DDEV.');

            return response()->json([
                'ok' => true,
                'message' => 'Files restored from DDEV.',
                'environment' => $this->environmentPayload($site, $env->refresh(), $token)['environment'],
            ]);
        } finally {
            Storage::delete($path);
        }
    }

    public function pushFilesChunk(Request $request, string $siteSlug, string $envSlug): JsonResponse
    {
        [$site, $env] = $this->authorise($request, $siteSlug, $envSlug, LocalAccessTokenService::ABILITY_PUSH);
        $this->refusePushToPod($env);

        $validated = $request->validate([
            'upload_id' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{16,80}$/'],
            'chunk_index' => ['required', 'integer', 'min:0'],
            'chunk_total' => ['required', 'integer', 'min:1', 'max:10000'],
            'files_chunk' => ['required', 'file', 'max:65536'],
        ]);

        if ((int) $validated['chunk_index'] >= (int) $validated['chunk_total']) {
            return response()->json(['message' => 'Invalid files chunk index.'], 422);
        }

        $directory = $this->filesChunkDirectory($site, $env, (string) $validated['upload_id']);
        Storage::makeDirectory($directory);

        $validated['files_chunk']->storeAs(
            $directory,
            sprintf('%06d.part', (int) $validated['chunk_index']),
        );

        return response()->json([
            'ok' => true,
            'upload_id' => $validated['upload_id'],
            'chunk_index' => (int) $validated['chunk_index'],
            'chunk_total' => (int) $validated['chunk_total'],
        ]);
    }

    public function completeFilesPush(Request $request, string $siteSlug, string $envSlug): JsonResponse
    {
        [$site, $env, $token] = $this->authorise($request, $siteSlug, $envSlug, LocalAccessTokenService::ABILITY_PUSH);
        $this->refusePushToPod($env);

        $validated = $request->validate([
            'upload_id' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{16,80}$/'],
            'chunk_total' => ['required', 'integer', 'min:1', 'max:10000'],
            'size' => ['nullable', 'integer', 'min:0'],
        ]);

        $directory = $this->filesChunkDirectory($site, $env, (string) $validated['upload_id']);
        $assembledPath = $directory . '/files.tar.gz';

        try {
            $this->assembleChunks($directory, (int) $validated['chunk_total'], $assembledPath, 'files');
            $bytes = Storage::size($assembledPath);
            $action = $this->recordDdevAccess($request, $site, $env, $token, 'push_files', $bytes, 'sync');

            $tarError = $this->unsafeTarPathMessage(Storage::path($assembledPath));
            if ($tarError !== null) {
                $action->fail($tarError);

                return response()->json(['message' => $tarError], 422);
            }

            $result = $this->provisioner->restoreFiles($env, Storage::path($assembledPath));

            if (! $result['success']) {
                $action->fail($result['output'] ?: 'Files restore failed.');

                return response()->json([
                    'message' => 'Files restore failed.',
                    'output' => $result['output'],
                ], 422);
            }

            $env->update(['status' => 'active', 'health_message' => null]);
            $action->succeed('Files restored from DDEV.');

            return response()->json([
                'ok' => true,
                'message' => 'Files restored from DDEV.',
                'environment' => $this->environmentPayload($site, $env->refresh(), $token)['environment'],
            ]);
        } finally {
            Storage::deleteDirectory($directory);
        }
    }

    public function spinup(Request $request, string $siteSlug, string $envSlug): JsonResponse
    {
        [$site, $env, $token] = $this->authorise($request, $siteSlug, $envSlug, LocalAccessTokenService::ABILITY_LIFECYCLE);

        $action = $this->recordDdevAccess($request, $site, $env, $token, 'spinup', null, 'restart');
        $env->update(['status' => 'provisioning', 'health_message' => 'Spinup requested from DDEV.']);

        $result = $this->attempt(fn (): array => $this->provisioner->resumeEnvironment($site, $env));
        if (! $result['success']) {
            $env->update(['status' => 'failed', 'health_ok' => false, 'health_message' => $result['output']]);
            $action->fail($result['output'] ?: 'Spinup failed.');

            return response()->json([
                'message' => 'Spinup failed.',
                'output' => $result['output'],
            ], 422);
        }

        $env->update(['status' => 'active', 'health_ok' => true, 'health_message' => null]);
        $action->succeed('Environment is running.');

        return response()->json([
            'ok' => true,
            'message' => 'Environment is running.',
            'environment' => $this->environmentPayload($site, $env->refresh(), $token)['environment'],
        ]);
    }

    public function pause(Request $request, string $siteSlug, string $envSlug): JsonResponse
    {
        [$site, $env, $token] = $this->authorise($request, $siteSlug, $envSlug, LocalAccessTokenService::ABILITY_LIFECYCLE);

        $action = $this->recordDdevAccess($request, $site, $env, $token, 'pause', null, 'restart');
        $env->update(['status' => 'pausing', 'health_message' => 'Pause requested from DDEV.']);

        $result = $this->attempt(fn (): array => $this->provisioner->pauseEnvironment($env));
        if (! $result['success']) {
            $env->update(['status' => 'active', 'health_message' => $result['output']]);
            $action->fail($result['output'] ?: 'Pause failed.');

            return response()->json([
                'message' => 'Pause failed.',
                'output' => $result['output'],
            ], 422);
        }

        $env->update(['status' => 'paused', 'health_ok' => false, 'health_message' => 'Paused from DDEV.']);
        $action->succeed('Environment paused.');

        return response()->json([
            'ok' => true,
            'message' => 'Environment paused.',
            'environment' => $this->environmentPayload($site, $env->refresh(), $token)['environment'],
        ]);
    }

    /**
     * Older add-ons and the CLI expect the archive in this one answer. They get the same scrubbed copy as newer
     * clients, by redirect, or null when a Pod's agent is too old and what leaves holds no production database.
     */
    private function copyOnPod(Request $request, Environment $env, LocalAccessToken $token, string $kind): JsonResponse|RedirectResponse|null
    {
        if (! $this->transfers->handles($env)) {
            return null;
        }
        if (! $this->transfers->canExport($env) && ! ($kind === 'db' && $this->transfers->scrubs($env))) {
            return null;
        }
        try {
            $transfer = $this->transfers->startPull($env, $token->user, [$kind], [
                'source' => 'ddev_api',
                'local_access_token_id' => $token->id,
                'ip' => $request->ip(),
                'user_agent' => substr($request->userAgent() ?? '', 0, 255),
            ], wait: true);
        } catch (DataTransferRefused $e) {
            return response()->json(['message' => $e->getMessage()], $e->status);
        }
        $url = $this->transfers->downloads($transfer)[$kind]['url'] ?? null;

        return $url === null
            ? response()->json(['message' => $transfer->error ?? 'The copy could not be made.'], 409)
            : redirect()->away($url);
    }

    private function exportFailure(Environment $env, DataExportRequest $export, string $fallback): JsonResponse
    {
        $message = $env->status === 'active'
            ? ($export->failure_reason ?: $fallback)
            : "{$env->name} is {$env->status}. Start it with `ddev lifna spinup`, then pull again.";

        return response()->json(['message' => $message], 409);
    }

    private function refusePushToPod(Environment $env): void
    {
        if ($this->transfers->handles($env)) {
            abort(409, 'Your copy of the DDEV add-on is too old to push to this environment. Update it with `ddev add-on get lifnaio/ddev-lifna`, then push again. Nothing was changed.');
        }
    }

    /**
     * A server that can't be reached throws. Without this the environment stays "pausing" and its Action stays running.
     *
     * @param  callable(): array<mixed>  $operation
     * @return array{success: bool, output: string}
     */
    private function attempt(callable $operation): array
    {
        try {
            $result = $operation();

            return [
                'success' => (bool) ($result['success'] ?? false),
                'output' => is_string($result['output'] ?? null) ? $result['output'] : '',
            ];
        } catch (\Throwable $e) {
            report($e);

            return [
                'success' => false,
                'output' => $e instanceof ServerExecutionUnavailableException ? $e->getMessage() : 'Lifna could not reach the server that runs this environment.',
            ];
        }
    }

    private function recordDdevAccess(
        Request $request,
        Site $site,
        Environment $env,
        LocalAccessToken $token,
        string $ddevAction,
        ?int $bytes = null,
        string $type = 'audit',
    ): \App\Models\Action {
        $action = $this->recorder->start(
            $type,
            $site,
            $env,
            $token->user,
            'DDEV ' . str_replace('_', ' ', $ddevAction),
        );

        $action->update([
            'metadata' => [
                'source' => 'ddev_api',
                'ddev_action' => $ddevAction,
                'local_access_token_id' => $token->id,
                'ip' => $request->ip(),
                'user_agent' => substr($request->userAgent() ?? '', 0, 255),
                'bytes' => $bytes,
            ],
        ]);

        return $action;
    }

    private function unsafeTarPathMessage(string $path): ?string
    {
        $process = new Process(['tar', '-tzf', $path]);
        $process->setTimeout(30);
        $process->run();

        if (! $process->isSuccessful()) {
            return 'Files archive could not be inspected safely.';
        }

        foreach (preg_split('/\r?\n/', trim($process->getOutput())) as $entry) {
            if ($entry === '') {
                continue;
            }

            if (
                str_starts_with($entry, '/')
                || $entry === '..'
                || str_starts_with($entry, '../')
                || str_contains($entry, '/../')
                || str_ends_with($entry, '/..')
            ) {
                return 'Files archive contains an unsafe path and was rejected.';
            }
        }

        return null;
    }

    private function databaseChunkDirectory(Site $site, Environment $env, string $uploadId): string
    {
        return "ddev-uploads/chunks/site-{$site->id}/env-{$env->id}/{$uploadId}";
    }

    private function filesChunkDirectory(Site $site, Environment $env, string $uploadId): string
    {
        return "ddev-uploads/file-chunks/site-{$site->id}/env-{$env->id}/{$uploadId}";
    }

    private function assembleDatabaseChunks(string $directory, int $chunkTotal, string $assembledPath): void
    {
        $this->assembleChunks($directory, $chunkTotal, $assembledPath, 'database');
    }

    private function assembleChunks(string $directory, int $chunkTotal, string $assembledPath, string $label): void
    {
        Storage::delete($assembledPath);

        $target = fopen(Storage::path($assembledPath), 'wb');
        if ($target === false) {
            abort(500, "Could not prepare {$label} upload.");
        }

        try {
            for ($index = 0; $index < $chunkTotal; $index++) {
                $chunk = $directory . '/' . sprintf('%06d.part', $index);
                if (! Storage::exists($chunk)) {
                    abort(422, "Missing {$label} chunk {$index}.");
                }

                $source = fopen(Storage::path($chunk), 'rb');
                if ($source === false) {
                    abort(500, "Could not read {$label} chunk {$index}.");
                }

                try {
                    stream_copy_to_stream($source, $target);
                } finally {
                    fclose($source);
                }
            }
        } finally {
            fclose($target);
        }
    }

    /**
     * @return array{success: bool, output: string, exit_code: int}
     */
    private function finalizeDatabaseRestore(Environment $env): array
    {
        $this->provisioner->clearInstallPendingMarker($env);
        $repair = $this->provisioner->repairRuntimeConfig($env);
        if (! ($repair['success'] ?? false)) {
            return [
                'success' => false,
                'output' => trim((string) ($repair['output'] ?? 'Runtime settings repair failed.')),
                'exit_code' => (int) ($repair['exit_code'] ?? 1),
            ];
        }

        $bootstrap = $this->provisioner->runDrushCommand($env, 'status --field=bootstrap');
        if (! ($bootstrap['success'] ?? false) || ! str_contains((string) ($bootstrap['output'] ?? ''), 'Successful')) {
            return [
                'success' => false,
                'output' => trim((string) ($bootstrap['output'] ?? 'Drush bootstrap check failed.')),
                'exit_code' => (int) ($bootstrap['exit_code'] ?? 1),
            ];
        }

        $cache = $this->provisioner->runDrushCommand($env, 'cr');

        return [
            'success' => (bool) ($cache['success'] ?? false),
            'output' => trim((string) ($cache['output'] ?? '')),
            'exit_code' => (int) ($cache['exit_code'] ?? 1),
        ];
    }

    private function environmentPayload(Site $site, Environment $env, LocalAccessToken $token): array
    {
        return [
            'site' => [
                'id' => $site->id,
                'name' => $site->name,
                'slug' => $site->slug,
                'status' => $site->status,
                'db_driver' => 'mariadb',
            ],
            'environment' => [
                'id' => $env->id,
                'name' => $env->name,
                'slug' => $env->slug,
                'type' => $env->type,
                'branch' => $env->branch,
                'url' => $env->url,
                'transfers' => $this->transfers->handles($env),
                'accepts_uploads' => $env->acceptsDataUploads(),
                'status' => $env->status,
                'php_version' => $env->php_version,
                'health_ok' => $env->health_ok,
                'health_message' => $env->health_message,
            ],
            'token' => [
                'name' => $token->name,
                'abilities' => $token->abilities,
                'expires_at' => $token->expires_at?->toIso8601String(),
            ],
        ];
    }
}
