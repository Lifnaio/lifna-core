<?php

namespace App\Services;

use App\Exceptions\ServerExecutionUnavailableException;
use App\Jobs\PrepareDataExportJob;
use App\Models\DataExportRequest;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use App\Notifications\DataExportReadyNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Yaml\Yaml;

class DataExportService
{
    public function __construct(
        private readonly SiteProvisioningService $provisioner,
        private readonly DataTransferService $transfers,
        private readonly DatabaseSanitizerService $sanitizer,
    ) {}

    /** A dev kit is for a developer's computer, so it follows the same rule as `ddev pull lifna`. */
    private function scrubs(string $type, Environment $env): bool
    {
        return $type === 'local_dev_kit' && $this->transfers->handles($env) && $this->transfers->scrubs($env);
    }

    public function createExport(User $user, Site $site, Environment $env, string $type, bool $queue = true): DataExportRequest
    {
        $request = DB::transaction(function () use ($user, $site, $env, $type): DataExportRequest {
            Site::whereKey($site->id)->lockForUpdate()->firstOrFail();
            if (DataExportRequest::where('site_id', $site->id)->whereIn('status', ['pending', 'processing'])->exists()) {
                throw ValidationException::withMessages(['type' => 'An export for this site is already in progress.']);
            }

            return DataExportRequest::create([
                'user_id' => $user->id,
                'site_id' => $site->id,
                'environment_id' => $env->id,
                'type' => $type,
                'status' => 'pending',
                'stage' => 'queued',
                'gdpr_warning_shown' => 'Acknowledged on ' . now()->toDateTimeString() . ' by user ' . $user->id,
            ]);
        });

        app(ActionRecorder::class)->start('audit', $site, $env, $user, 'Requested data export')->succeed('Export queued.');
        if ($queue) {
            try {
                PrepareDataExportJob::dispatch($request->id)->onQueue('default')->afterCommit();
            } catch (\Throwable $exception) {
                $request->update(['status' => 'failed', 'stage' => 'failed', 'failure_reason' => 'The export could not be queued. Try again in a few minutes.']);
                throw $exception;
            }
        } else {
            $this->runExport($request, notify: false);
            $request->refresh();
        }

        return $request;
    }

    public function runExport(DataExportRequest $request, bool $notify = true): void
    {
        if (! DataExportRequest::whereKey($request->id)->where('status', 'pending')->update(['status' => 'processing', 'stage' => 'preparing'])) {
            return;
        }

        try {
            $site = $request->site()->first();
            $env = $request->environment()->first();
            $user = $request->user()->first();
            if (! $site || ! $env || ! $user || $env->site_id !== $site->id || $env->status !== 'active' || Gate::forUser($user)->denies('update', $site)) {
                throw new \RuntimeException('Export source is unavailable.');
            }
            $this->processExport($request, $site, $env);
        } catch (\Throwable $e) {
            $this->cleanupIncomplete($request);
            $reason = $this->failureReason($e);
            $request->update(['status' => 'failed', 'stage' => 'failed', 'failure_reason' => $reason]);
            app(ActionRecorder::class)->start('audit', $request->site()->first(), $request->environment()->first(), $request->user()->first(), 'Data export failed')->fail('Export failed: ' . $reason);
            Log::error('Export failed', ['request_id' => $request->id, 'error' => $e->getMessage()]);

            return;
        }

        app(ActionRecorder::class)->start('audit', $site, $env, $user, 'Data export completed')
            ->succeed($this->scrubs($request->type, $env) ? 'Export ready, with personal data removed.' : 'Export ready.');
        // A DDEV or CLI pull downloads the export in the same request, so there is nothing to come back for.
        if (! $notify) {
            return;
        }
        try {
            $user->notify(new DataExportReadyNotification($request));
        } catch (\Throwable) {
            Log::warning('Export notification failed', ['request_id' => $request->id]);
        }
    }

    private function processExport(DataExportRequest $request, Site $site, Environment $env): void
    {
        $basePath = config('lifna.exports_path') . '/' . $site->id;
        File::ensureDirectoryExists($basePath, 0700, true);
        $filePath = $basePath . '/export-' . $request->id . '-' . bin2hex(random_bytes(16)) . '.encrypted';
        $key = sodium_crypto_secretstream_xchacha20poly1305_keygen();
        $request->update(['file_path' => $filePath]);
        $output = fopen($filePath, 'x+b');
        if ($output === false) {
            throw new \RuntimeException('Unable to create export.');
        }
        chmod($filePath, 0600);
        try {
            $writer = new EncryptedExportWriter($output, $key);
            $type = match ($request->type) {
                'site_db' => 'database',
                'site_files' => 'files',
                'site_code' => 'code',
                'full_site', 'local_dev_kit' => null,
                default => throw new \RuntimeException('Unsupported export type.'),
            };
            if ($type !== null) {
                $result = $this->provisioner->streamExportComponent($env, $type, $writer->push(...));
                if (! $result['success']) {
                    throw $this->componentFailure($type, $result);
                }
                $writer->finish();
            } else {
                $this->writeEncryptedBundle($request, $site, $env, $basePath, $key, $writer);
            }
        } catch (\Throwable $exception) {
            fclose($output);
            File::delete($filePath);
            throw $exception;
        }
        fclose($output);
        $size = (int) filesize($filePath);
        $disk = $this->sharedDisk();
        if ($disk !== null) {
            $filePath = $this->moveToSharedDisk($disk, $request, $site, $filePath, $size);
        }
        $request->setExportKey($key);

        $request->update([
            'status' => 'ready',
            'stage' => 'ready',
            'expires_at' => now()->addHours(config('lifna.export_expiry_hours', 168)),
            'storage_disk' => $disk,
            'file_path' => $filePath,
            'file_size' => $size,
            'download_token' => bin2hex(random_bytes(32)),
            'encrypted_key' => $request->encrypted_key,
        ]);
    }

    /**
     * Where finished exports go when this server's own disk won't do. Without local Docker (Laravel Cloud)
     * the queue worker that builds an export and the web server that serves it have separate, small,
     * temporary disks. Pod exports already need the backup disk, so it is always there.
     */
    private function sharedDisk(): ?string
    {
        $disk = config('lifna.backup_offsite.disk');

        return ! LocalDocker::enabled() && is_string($disk) && $disk !== '' ? $disk : null;
    }

    private function moveToSharedDisk(string $disk, DataExportRequest $request, Site $site, string $filePath, int $size): string
    {
        $remote = 'lifna-exports/' . $site->id . '/' . basename($filePath);
        // Recorded first, so a failure or a killed worker part-way leaves something to delete.
        $request->update(['storage_disk' => $disk, 'file_path' => $remote, 'stage' => 'packaging']);
        $stream = fopen($filePath, 'rb');
        if ($stream === false) {
            throw new \RuntimeException('Could not read the finished export.');
        }
        try {
            Storage::disk($disk)->put($remote, $stream);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
            File::delete($filePath);
        }
        if (Storage::disk($disk)->size($remote) !== $size) {
            throw new \RuntimeException('The stored export is not the size Lifna uploaded.');
        }

        return $remote;
    }

    /** Whether the export's file is gone, including when it was never there. */
    public function deleteFile(DataExportRequest $request): bool
    {
        $path = $request->file_path;
        if (! $path) {
            return true;
        }
        if ($request->storage_disk) {
            try {
                return Storage::disk($request->storage_disk)->delete($path);
            } catch (\Throwable $e) {
                Log::warning('Unable to delete stored export', ['request_id' => $request->id, 'error' => $e->getMessage()]);

                return false;
            }
        }

        return ! is_file($path) || File::delete($path);
    }

    /** @param  array<mixed>  $result */
    private function componentFailure(string $type, array $result): \RuntimeException
    {
        $output = is_string($result['output'] ?? null) ? trim($result['output']) : '';

        return new \RuntimeException("Could not export the {$type}" . ($output === '' ? '.' : ': ' . $output));
    }

    private function failureReason(\Throwable $e): string
    {
        // Only messages Lifna writes itself are shown. Subclasses of RuntimeException (PDO, HTTP
        // clients, Symfony) can carry hostnames, SQL or credentials, so they get a generic reason.
        $own = $e::class === \RuntimeException::class || $e instanceof ServerExecutionUnavailableException;
        $message = $own ? trim($e->getMessage()) : '';

        return $message === '' ? 'Lifna hit an unexpected error while preparing the export.' : Str::limit($message, 1000);
    }

    public function cleanupIncomplete(DataExportRequest $request): void
    {
        if (! $request->site_id || ! $request->id) {
            return;
        }
        if ($request->storage_disk) {
            $this->deleteFile($request);
        }
        $directory = config()->string('lifna.exports_path') . '/' . (int) $request->site_id;
        $prefix = $directory . '/export-' . (int) $request->id . '-';
        foreach (array_merge(glob($prefix . '*.part') ?: [], glob($prefix . '*.encrypted') ?: []) as $path) {
            File::delete($path);
        }
    }

    private function writeEncryptedBundle(DataExportRequest $request, Site $site, Environment $env, string $basePath, string $key, EncryptedExportWriter $writer): void
    {
        $scrubbed = $this->scrubs($request->type, $env);
        $parts = [];
        $outputs = [];
        try {
            $databaseName = $site->usesMariadb() ? 'database.sql.gz' : 'database.sqlite.gz';
            $names = ['database' => $databaseName, 'files' => 'files.tar.gz', 'code' => 'code.tar.gz'];
            $writers = [];
            $sizes = [];
            $consumers = [];
            foreach (array_keys($names) as $type) {
                $path = $basePath . '/export-' . $request->id . '-' . $type . '-' . bin2hex(random_bytes(16)) . '.part';
                $parts[$type] = $path;
                $output = fopen($path, 'x+b');
                if ($output === false) {
                    throw new \RuntimeException('Unable to prepare export.');
                }
                $outputs[$type] = $output;
                chmod($path, 0600);
                $writers[$type] = new EncryptedExportWriter($output, $key);
                $sizes[$type] = 0;
                $consumers[$type] = function (string $chunk) use ($type, $writers, &$sizes): void {
                    $sizes[$type] += strlen($chunk);
                    $writers[$type]->push($chunk);
                };
            }
            // Asked for together, so a Pod can cut all of it from one copy of the site.
            $result = $this->provisioner->streamExportComponents($env, $consumers, $scrubbed ? $this->sanitizer->resolveRules($env) : null);
            if (! $result['success']) {
                throw $this->componentFailure($result['component'] ?? 'site', $result);
            }
            foreach ($names as $type => $name) {
                $writers[$type]->finish();
                fclose($outputs[$type]);
                $entries[$name] = ['path' => $parts[$type], 'size' => $sizes[$type]];
            }
            $request->update(['stage' => 'packaging']);
            $tar = new ExportTarStream($writer);
            if ($request->type === 'local_dev_kit') {
                $metadata = [
                    '.lifna/environment.json' => $this->generateLifnaManifest($site, $env, 'database.sql.gz'),
                    '.ddev/config.yaml' => $this->generateDdevConfig($site, $env),
                    'README.md' => $this->generateLocalDevReadme($site, $env, 'database.sql.gz', $scrubbed),
                    'CLAUDE.md' => $this->generateAgentContext($site, $env),
                    'AGENTS.md' => $this->generateAgentContext($site, $env),
                    'lifna-local-setup.sh' => $this->generateLocalSetupScript($site, 'database.sql.gz'),
                ];
                foreach ($metadata as $name => $contents) {
                    $tar->add($name, strlen($contents), fn (callable $write) => $write($contents), str_ends_with($name, '.sh') ? 0750 : 0644);
                }
            }
            foreach ($entries as $name => $entry) {
                $tar->add(($request->type === 'local_dev_kit' ? 'lifna-export/' : '') . $name, $entry['size'], function (callable $write) use ($entry, $key): void {
                    $input = fopen($entry['path'], 'rb');
                    if ($input === false) {
                        throw new \RuntimeException('Unable to read export component.');
                    }
                    try {
                        app(EncryptedExportStream::class)->decryptEach($input, $write, $key);
                    } finally {
                        fclose($input);
                    }
                    // Queue workers have small disks, and the archive now holds this part too.
                    File::delete($entry['path']);
                });
            }
            $tar->finish();
        } finally {
            foreach (array_filter($outputs, is_resource(...)) as $output) {
                fclose($output);
            }
            File::delete(array_values($parts));
        }
    }

    /** @return array{php_version: string, database_label: string, yaml: string} the versions a local copy should run */
    public function localRuntime(Site $site, Environment $env): array
    {
        $version = $this->localDatabaseVersion();

        return [
            'php_version' => $env->phpVersion(),
            'database_label' => "MariaDB {$version}",
            'yaml' => trim(Yaml::dump([
                'type' => $this->ddevProjectType($site, $env),
                'php_version' => $env->phpVersion(),
                'database' => ['type' => 'mariadb', 'version' => $version],
            ], 4, 2)),
        ];
    }

    /** DDEV names a minor release, while the image Lifna runs may follow a whole major. */
    private function localDatabaseVersion(): string
    {
        $tag = str(config()->string('lifna.mariadb.image'))->afterLast(':')->match('/^\d+(?:\.\d+)?/')->toString();

        return $tag === '' || $tag === '11' ? '11.8' : $tag;
    }

    private function generateDdevConfig(Site $site, Environment $env): string
    {
        $config = [
            'name' => $this->ddevProjectName($site),
            'type' => $this->ddevProjectType($site, $env),
            'docroot' => 'web',
            'php_version' => $env->phpVersion(),
            'webserver_type' => 'nginx-fpm',
            'xdebug_enabled' => false,
            'additional_hostnames' => [],
            'additional_fqdns' => [],
            'database' => [
                'type' => 'mariadb',
                'version' => $this->localDatabaseVersion(),
            ],
            'use_dns_when_possible' => true,
            'composer_version' => '2',
            'web_environment' => [
                'LIFNA_BASE_URL=' . rtrim((string) config('app.url'), '/'),
                'LIFNA_SITE=' . $site->slug,
                'LIFNA_ENVIRONMENT=' . $env->slug,
            ],
        ];

        return "# Generated by Lifna for local Drupal development.\n" . Yaml::dump($config, 4, 2);
    }

    private function generateLifnaManifest(Site $site, Environment $env, string $dbFile): string
    {
        return json_encode([
            'generated_by' => 'lifna',
            'lifna' => [
                'base_url' => rtrim((string) config('app.url'), '/'),
            ],
            'site' => [
                'name' => $site->name,
                'slug' => $site->slug,
                'git_remote_url' => $this->safeGitRemote($site->git_remote_url),
                'default_branch' => $site->git_default_branch,
                'develop_branch' => $site->git_develop_branch,
            ],
            'environment' => [
                'name' => $env->name,
                'slug' => $env->slug,
                'type' => $env->type,
                'branch' => $env->branch,
                'url' => $env->url,
            ],
            'runtime' => [
                'docroot' => 'web',
                'php_version' => $env->phpVersion(),
                'drupal_version' => $this->drupalVersion($site, $env),
                'drupal_package' => $site->drupal_package,
            ],
            'database' => [
                'driver' => 'mariadb',
                'export' => 'lifna-export/' . $dbFile,
            ],
            'exports' => [
                'code' => 'lifna-export/code.tar.gz',
                'files' => 'lifna-export/files.tar.gz',
            ],
            'local_runner' => [
                'name' => 'ddev',
                'config' => '.ddev/config.yaml',
                'provider' => '.ddev/providers/lifna.yaml',
                'command' => '.ddev/commands/host/lifna',
            ],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    }

    private function generateLocalSetupScript(Site $site, string $dbFile): string
    {
        $siteName = $this->shellQuote($site->name);

        return <<<SH
#!/usr/bin/env bash
set -euo pipefail

SITE_NAME={$siteName}
DB_DRIVER='mariadb'
DB_FILE={$this->shellQuote($dbFile)}
EXPORT_DIR="lifna-export"
LIFNA_ENV_FILE=".lifna/environment.json"

if ! command -v ddev >/dev/null 2>&1; then
    echo "DDEV is required before setting up \${SITE_NAME}: https://ddev.readthedocs.io/"
    exit 1
fi

if [ ! -f "\${EXPORT_DIR}/code.tar.gz" ]; then
    echo "Run this script from the extracted Lifna local dev kit root."
    exit 1
fi

echo "Using Lifna environment manifest: \${LIFNA_ENV_FILE}"

tar -xzf "\${EXPORT_DIR}/code.tar.gz" -C .
mkdir -p web/sites/default
tar -xzf "\${EXPORT_DIR}/files.tar.gz" -C web/sites/default

# Adds `ddev pull lifna`, `ddev push lifna` and `ddev lifna`. Keeping it out of this archive means it's never out of date.
ddev add-on get lifnaio/ddev-lifna
ddev start
ddev composer install
ddev import-db --file="\${EXPORT_DIR}/\${DB_FILE}"

ddev drush updb -y
ddev drush cr

echo "Local copy ready: \$(ddev describe -j | sed -n 's/.*"primary_url":"\\([^"]*\\)".*/\\1/p')"
SH;
    }

    private function generateLocalDevReadme(Site $site, Environment $env, string $dbFile, bool $scrubbed): string
    {
        $dbDriver = 'MariaDB';
        $personalData = $scrubbed
            ? 'Lifna removed account emails and passwords, sessions, logs, Webform submissions and contact messages from this database. Sign in with `ddev drush uli`. Other fields and uploaded files can still hold personal data, so keep this archive private,'
            : 'This archive can contain personal data. Keep it private,';
        $repo = $this->safeGitRemote($site->git_remote_url) ?: 'Not connected to an external Git remote';

        return <<<MD
# {$site->name} Lifna local dev kit

This kit was generated by Lifna for the `{$env->name}` environment on branch `{$env->branch}`.
Lifna is the source of truth for the environment; DDEV is the local runner generated from that Lifna context.

## Quick start

1. Install DDEV.
2. Extract this archive into an empty project folder.
3. Run `./lifna-local-setup.sh`.
4. Open the local site with `ddev launch`.

## Included

- `.lifna/environment.json` with the Lifna site, environment, runtime, database, and export metadata.
- `.ddev/config.yaml` generated from the Lifna runtime so DDEV can run the local copy.
- `lifna-local-setup.sh`, which also installs the Lifna add-on for DDEV.
- `CLAUDE.md` and `AGENTS.md` so Claude Code and Codex start with the right Lifna/DDEV context.
- `lifna-export/code.tar.gz` with the Drupal codebase, excluding `vendor`, `.git`, DB files, and public files.
- `lifna-export/files.tar.gz` with `web/sites/default/files`.
- `lifna-export/{$dbFile}` with the {$dbDriver} database export.

## Lifna DDEV commands

Create a DDEV access token on the site's Data and local development page in Lifna, run the `ddev lifna connect` command it shows, and then:

- `ddev pull lifna` pulls the Lifna environment database and user files into DDEV.
- `ddev push lifna` pushes local database and user files back to the linked Lifna environment.
- `ddev lifna status` shows the linked environment.
- `ddev lifna spinup` starts or recreates the linked Lifna environment.
- `ddev lifna pause` pauses the linked Lifna environment.
- `ddev lifna open` prints the Lifna environment URL.

Code remains Git-first. These commands do not deploy local code.

Git remote: `{$repo}`

{$personalData} do not commit the export files, and delete it when you no longer need the local copy.
MD;
    }

    private function generateAgentContext(Site $site, Environment $env): string
    {
        $repo = $this->safeGitRemote($site->git_remote_url) ?: 'No external Git remote is connected in Lifna.';
        $phpVersion = $env->phpVersion();

        return <<<MD
# {$site->name} - Lifna local Drupal development

This repository is a Lifna-managed Drupal site. Lifna is the source of truth for environments; DDEV is only the local runner.

## Commands

- `ddev start` to run the site.
- `ddev composer <...>` instead of host Composer.
- `ddev drush <...>` instead of host Drush.
- `ddev npm <...>` if the project has frontend tooling.
- `ddev drush updb -y && ddev drush cr` after pulling code or importing data.
- `ddev pull lifna` to refresh local database and files from Lifna.
- `ddev push lifna` to push local database and files to the linked Lifna environment.
- `ddev lifna status`, `ddev lifna spinup`, and `ddev lifna pause` for Lifna environment lifecycle.

## Project context

- Drupal docroot: `web`
- PHP runtime: `{$phpVersion}`
- Lifna environment: `{$env->name}` (`{$env->slug}`)
- Source branch: `{$env->branch}`
- Git remote: `{$repo}`
- Lifna manifest: `.lifna/environment.json`

## Guardrails

- Do not commit database dumps, uploaded files exports, or generated local secrets.
- Keep `.ddev/` changes local unless the project intentionally versions DDEV config.
- Prefer Drupal config, Composer, and Drush workflows over editing generated runtime files.
MD;
    }

    private function ddevProjectName(Site $site): string
    {
        $name = strtolower((string) preg_replace('/[^a-z0-9-]+/', '-', $site->slug));
        $name = trim((string) preg_replace('/-+/', '-', $name), '-');

        return $name !== '' ? $name : 'lifna-site';
    }

    private function ddevProjectType(Site $site, Environment $env): string
    {
        return str_starts_with((string) $this->drupalVersion($site, $env), '11') ? 'drupal11' : 'drupal10';
    }

    /** What the environment last reported, since a site can be upgraded after Lifna created it. */
    private function drupalVersion(Site $site, Environment $env): ?string
    {
        $reported = $env->runtime_versions['drupal'] ?? null;

        return is_string($reported) && $reported !== '' ? $reported : $site->drupal_version;
    }

    private function shellQuote(string $value): string
    {
        return "'" . str_replace("'", "'\"'\"'", $value) . "'";
    }

    private function safeGitRemote(?string $remote): ?string
    {
        if (! $remote) {
            return null;
        }
        if (preg_match('/^git@[A-Za-z0-9.-]+:[A-Za-z0-9._\/-]+$/', $remote)) {
            return $remote;
        }
        $parts = parse_url($remote);
        if (! is_array($parts) || ! in_array($parts['scheme'] ?? '', ['http', 'https'], true) || empty($parts['host'])) {
            return null;
        }

        return $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . ($parts['path'] ?? '');
    }

    public function getDownloadResponse(DataExportRequest $request): \Symfony\Component\HttpFoundation\BinaryFileResponse|\Symfony\Component\HttpFoundation\StreamedResponse
    {
        if (! $request->isReady()) {
            throw new \RuntimeException('Export not ready or expired.');
        }

        $request->update(['downloaded_at' => now()]);

        // Log download for GDPR audit trail — do not log file contents
        Log::info('Data export downloaded', [
            'export_id' => $request->id,
            'user_id' => $request->user_id,
            'site_id' => $request->site_id,
            'type' => $request->type,
        ]);

        $key = $request->getExportKeyDecrypted();
        if ($key !== null) {
            $path = (string) $request->file_path;
            $disk = $request->storage_disk;
            $site = $request->site()->first();
            $filename = 'lifna-export-' . $request->id . ($request->type === 'site_db' ? ($site?->usesMariadb() ? '.sql.gz' : '.sqlite.gz') : '.tar.gz');
            $response = response()->streamDownload(function () use ($path, $disk, $key): void {
                $input = $disk ? StoredObjectStream::open($disk, $path) : fopen($path, 'rb');
                $output = fopen('php://output', 'wb');
                if (! is_resource($input) || $output === false) {
                    throw new \RuntimeException('Export unavailable.');
                }
                try {
                    app(EncryptedExportStream::class)->decrypt($input, $output, $key);
                } finally {
                    fclose($input);
                    fclose($output);
                }
            }, $filename, ['Content-Type' => 'application/octet-stream']);
        } else {
            $response = response()->download($request->file_path);
        }
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');

        return $response;
    }

    public function expireOldExports(): int
    {
        $count = 0;
        $staleBefore = now()->subHours(2);
        DataExportRequest::whereIn('status', ['pending', 'processing'])
            ->where('updated_at', '<', $staleBefore)
            ->each(function (DataExportRequest $req) use ($staleBefore): void {
                $claimed = DataExportRequest::whereKey($req->id)
                    ->whereIn('status', ['pending', 'processing'])
                    ->where('updated_at', '<', $staleBefore)
                    ->update(['status' => 'failed', 'stage' => 'failed', 'failure_reason' => 'The export took longer than two hours and was stopped.']);
                if (! $claimed) {
                    return;
                }
                $this->cleanupIncomplete($req);
                app(ActionRecorder::class)->start('audit', $req->site()->first(), $req->environment()->first(), $req->user()->first(), 'Data export failed')->fail('Export timed out.');
            });
        DataExportRequest::where('expires_at', '<', now())
            ->where('status', 'ready')
            ->each(function ($req) use (&$count): void {
                if (! $this->deleteFile($req)) {
                    Log::warning('Unable to remove expired export', ['request_id' => $req->id]);

                    return;
                }
                $req->update(['status' => 'expired', 'stage' => 'expired', 'encrypted_key' => null]);
                app(ActionRecorder::class)->start('audit', $req->site()->first(), $req->environment()->first(), $req->user()->first(), 'Data export expired')->succeed('Export expired.');
                $count++;
            });

        return $count;
    }
}
