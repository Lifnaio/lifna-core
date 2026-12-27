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
    public function __construct(private readonly SiteProvisioningService $provisioner) {}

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

        app(ActionRecorder::class)->start('audit', $site, $env, $user, 'Data export completed')->succeed('Export ready.');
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
        $parts = [];
        try {
            $databaseName = $site->usesMariadb() ? 'database.sql.gz' : 'database.sqlite.gz';
            foreach (['database' => $databaseName, 'files' => 'files.tar.gz', 'code' => 'code.tar.gz'] as $type => $name) {
                $path = $basePath . '/export-' . $request->id . '-' . $type . '-' . bin2hex(random_bytes(16)) . '.part';
                $parts[] = $path;
                $output = fopen($path, 'x+b');
                if ($output === false) {
                    throw new \RuntimeException('Unable to prepare export.');
                }
                chmod($path, 0600);
                try {
                    $partWriter = new EncryptedExportWriter($output, $key);
                    $size = 0;
                    $result = $this->provisioner->streamExportComponent($env, $type, function (string $chunk) use ($partWriter, &$size): void {
                        $size += strlen($chunk);
                        $partWriter->push($chunk);
                    });
                    if (! $result['success']) {
                        throw $this->componentFailure($type, $result);
                    }
                    $partWriter->finish();
                } finally {
                    fclose($output);
                }
                $entries[$name] = ['path' => $path, 'size' => $size];
            }
            $request->update(['stage' => 'packaging']);
            $tar = new ExportTarStream($writer);
            if ($request->type === 'local_dev_kit') {
                $metadata = [
                    '.lifna/environment.json' => $this->generateLifnaManifest($site, $env, 'database.sql.gz'),
                    '.ddev/config.yaml' => $this->generateDdevConfig($site, $env),
                    '.ddev/providers/lifna.yaml' => $this->generateDdevProvider(),
                    '.ddev/commands/host/lifna' => $this->generateDdevLifnaCommand(),
                    '.ddev/lifna/client.sh' => $this->generateDdevLifnaClient(),
                    'README.md' => $this->generateLocalDevReadme($site, $env, 'database.sql.gz'),
                    'CLAUDE.md' => $this->generateAgentContext($site, $env),
                    'AGENTS.md' => $this->generateAgentContext($site, $env),
                    'lifna-local-setup.sh' => $this->generateLocalSetupScript($site, 'database.sql.gz'),
                ];
                foreach ($metadata as $name => $contents) {
                    $tar->add($name, strlen($contents), fn (callable $write) => $write($contents), str_ends_with($name, '.sh') || $name === '.ddev/commands/host/lifna' ? 0750 : 0644);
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
                });
            }
            $tar->finish();
        } finally {
            File::delete($parts);
        }
    }

    private function generateDdevConfig(Site $site, Environment $env): string
    {
        $config = [
            'name' => $this->ddevProjectName($site),
            'type' => $this->ddevProjectType($site),
            'docroot' => 'web',
            'php_version' => (string) ($site->php_version ?: config('lifna.default_php_version', '8.4')),
            'webserver_type' => 'nginx-fpm',
            'xdebug_enabled' => false,
            'additional_hostnames' => [],
            'additional_fqdns' => [],
            'database' => [
                'type' => 'mariadb',
                'version' => '10.11',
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
                'php_version' => (string) ($site->php_version ?: config('lifna.default_php_version', '8.4')),
                'drupal_version' => $site->drupal_version,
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

    private function generateDdevProvider(): string
    {
        return <<<'YAML'
# Generated by Lifna.
#
# Native DDEV provider integration:
#   ddev pull lifna   # pull database + user files from Lifna
#   ddev push lifna   # push database + user files to Lifna
#
# Code remains Git-first; this provider only syncs database and user-generated files.

info_command:
  command: |
    bash .ddev/lifna/client.sh info

auth_command:
  command: |
    bash .ddev/lifna/client.sh auth

db_pull_command:
  command: |
    bash .ddev/lifna/client.sh pull-db

files_pull_command:
  command: |
    bash .ddev/lifna/client.sh pull-files

db_push_command:
  command: |
    bash .ddev/lifna/client.sh push-db

files_push_command:
  command: |
    bash .ddev/lifna/client.sh push-files
YAML;
    }

    private function generateDdevLifnaCommand(): string
    {
        return <<<'SH'
#!/usr/bin/env bash
## Description: Manage this Lifna-linked environment
## Usage: lifna [connect|status|spinup|pause|open|auth|login]
## Example: ddev lifna status

set -euo pipefail

subcommand="${1:-status}"
shift || true

case "${subcommand}" in
  connect)
    lifna_site=""
    lifna_environment=""
    lifna_base_url="https://app.lifna.io"
    lifna_dev_mode="0"
    lifna_token="${LIFNA_TOKEN:-}"

    while [ "$#" -gt 0 ]; do
      case "$1" in
        --site=*)
          lifna_site="${1#*=}"
          if [ -z "${lifna_site}" ]; then
            if [ -n "${2:-}" ] && [[ "${2}" != --* ]]; then
              lifna_site="$2"
              shift
            else
              echo "Missing value for --site." >&2
              exit 64
            fi
          fi
          ;;
        --site)
          if [ -z "${2:-}" ] || [[ "${2}" == --* ]]; then
            echo "Missing value for --site." >&2
            exit 64
          fi
          lifna_site="$2"
          shift
          ;;
        --environment=*)
          lifna_environment="${1#*=}"
          if [ -z "${lifna_environment}" ]; then
            if [ -n "${2:-}" ] && [[ "${2}" != --* ]]; then
              lifna_environment="$2"
              shift
            else
              echo "Missing value for --environment." >&2
              exit 64
            fi
          fi
          ;;
        --environment)
          if [ -z "${2:-}" ] || [[ "${2}" == --* ]]; then
            echo "Missing value for --environment." >&2
            exit 64
          fi
          lifna_environment="$2"
          shift
          ;;
        --base-url=*)
          lifna_base_url="${1#*=}"
          if [ -z "${lifna_base_url}" ]; then
            if [ -n "${2:-}" ] && [[ "${2}" != --* ]]; then
              lifna_base_url="$2"
              shift
            else
              echo "Missing value for --base-url." >&2
              exit 64
            fi
          fi
          lifna_base_url="${lifna_base_url%/}"
          ;;
        --base-url)
          if [ -z "${2:-}" ] || [[ "${2}" == --* ]]; then
            echo "Missing value for --base-url." >&2
            exit 64
          fi
          lifna_base_url="${2%/}"
          shift
          ;;
        --dev)
          lifna_dev_mode="1"
          ;;
        *)
          echo "Unknown option for ddev lifna connect: $1" >&2
          exit 64
          ;;
      esac
      shift
    done

    if [ -z "${lifna_site}" ] || [ -z "${lifna_environment}" ]; then
      cat >&2 <<'USAGE'
Usage: ddev lifna connect --site=<site> --environment=<environment> [--base-url=https://app.lifna.io] [--dev]
USAGE
      exit 64
    fi

    case "${lifna_base_url}" in
      https://*.lifna.site|http://*.lifna.site)
        echo "--base-url should be the Lifna app URL, not the Drupal site URL." >&2
        echo "Use https://app.lifna.io unless your Lifna page shows a different app host." >&2
        exit 64
        ;;
    esac

    if [ -z "${lifna_token}" ]; then
      printf "LIFNA_TOKEN: " >&2
      IFS= read -r -s lifna_token
      printf "\n" >&2
    fi

    if [ -z "${lifna_token}" ]; then
      echo "Missing LIFNA_TOKEN." >&2
      exit 64
    fi

    ddev config --web-environment-add="LIFNA_BASE_URL=${lifna_base_url}"
    ddev config --web-environment-add="LIFNA_SITE=${lifna_site}"
    ddev config --web-environment-add="LIFNA_ENVIRONMENT=${lifna_environment}"
    ddev config --web-environment-add="LIFNA_TOKEN=${lifna_token}"

    if [ "${lifna_dev_mode}" = "1" ]; then
      ddev config --web-environment-add="LIFNA_DEV_MODE=1"
    fi

    ddev restart
    echo "Connected this DDEV project to Lifna ${lifna_site}/${lifna_environment}."
    ;;
  status|spinup|pause|open|auth|login|info)
    if [ -n "${LIFNA_TOKEN:-}" ]; then
      bash .ddev/lifna/client.sh "${subcommand}" "$@"
    else
      ddev exec bash .ddev/lifna/client.sh "${subcommand}" "$@"
    fi
    ;;
  *)
    cat >&2 <<'USAGE'
Usage: ddev lifna [connect|status|spinup|pause|open|auth|login]

Native data sync uses DDEV's provider commands:
  ddev pull lifna
  ddev push lifna
USAGE
    exit 64
    ;;
esac
SH;
    }

    private function generateDdevLifnaClient(): string
    {
        return <<<'SH'
#!/usr/bin/env bash
set -euo pipefail

manifest=".lifna/environment.json"
downloads=".ddev/.downloads"
database_chunk_size="${LIFNA_DATABASE_CHUNK_SIZE:-768k}"
files_chunk_size="${LIFNA_FILES_CHUNK_SIZE:-${database_chunk_size}}"
upload_retry_count="${LIFNA_UPLOAD_RETRIES:-5}"
upload_retry_delay="${LIFNA_UPLOAD_RETRY_DELAY:-2}"
upload_retry_max_time="${LIFNA_UPLOAD_RETRY_MAX_TIME:-300}"

json_value() {
  python3 - "$1" "$manifest" <<'PY'
import json
import sys

path = sys.argv[1].split(".")
with open(sys.argv[2], "r", encoding="utf-8") as handle:
    data = json.load(handle)

value = data
for part in path:
    value = value.get(part) if isinstance(value, dict) else None
    if value is None:
        break

print("" if value is None else value)
PY
}

lifna_site="${LIFNA_SITE:-$(json_value site.slug)}"
lifna_environment="${LIFNA_ENVIRONMENT:-$(json_value environment.slug)}"
lifna_base_url="${LIFNA_BASE_URL:-}"
lifna_token="${LIFNA_TOKEN:-}"
lifna_environment_type="${LIFNA_ENVIRONMENT_TYPE:-$(json_value environment.type)}"

if [ -z "${lifna_base_url}" ] && [ -f "${manifest}" ]; then
  lifna_base_url="$(json_value lifna.base_url)"
fi

api_path="/api/ddev/v1/sites/${lifna_site}/environments/${lifna_environment}"

require_context() {
  if [ -z "${lifna_base_url}" ] || [ -z "${lifna_site}" ] || [ -z "${lifna_environment}" ]; then
    echo "Missing Lifna context. Set LIFNA_BASE_URL, LIFNA_SITE, and LIFNA_ENVIRONMENT or regenerate the Lifna local dev kit." >&2
    exit 64
  fi
}

require_token() {
  if [ -z "${lifna_token}" ]; then
    cat >&2 <<'TOKEN'
Missing LIFNA_TOKEN.

Create a Lifna local access token in your Lifna account, then add it locally:
  ddev config --web-environment-add="LIFNA_TOKEN=..."
  ddev restart

Do not commit tokens to Git.
TOKEN
    exit 64
  fi
}

validate_base_url() {
  local trusted_url="https://app.lifna.io"
  local legacy_trusted_url="https://app.lifna.com"

  if [ "${LIFNA_DEV_MODE:-0}" = "1" ]; then
    case "${lifna_base_url}" in
      https://*|http://localhost:*|http://localhost|http://127.0.0.1:*|http://127.0.0.1|http://[::1]:*|http://[::1])
        return 0
        ;;
      *)
        echo "Dev mode allows HTTPS and local HTTP URLs only." >&2
        exit 64
        ;;
    esac
  fi

  if [ "${lifna_base_url}" != "${trusted_url}" ] && [ "${lifna_base_url}" != "${legacy_trusted_url}" ]; then
    echo "Refusing untrusted Lifna URL: ${lifna_base_url}" >&2
    echo "Expected ${trusted_url}. Set LIFNA_DEV_MODE=1 only for local Lifna development." >&2
    exit 64
  fi
}

curl_lifna() {
  require_context
  validate_base_url
  require_token
  curl --fail --silent --show-error \
    -H "Authorization: Bearer ${lifna_token}" \
    -H "Accept: application/json" \
    "$@"
}

post_lifna() {
  curl_lifna -X POST "${lifna_base_url}${api_path}/$1"
}

upload_lifna() {
  curl_lifna \
    --connect-timeout 30 \
    --retry "${upload_retry_count}" \
    --retry-delay "${upload_retry_delay}" \
    --retry-max-time "${upload_retry_max_time}" \
    --retry-all-errors \
    "$@"
}

upload_id() {
  python3 - <<'PY'
import secrets
print(secrets.token_hex(16))
PY
}

file_size() {
  wc -c < "$1" | tr -d '[:space:]'
}

push_database_chunks() {
  local database_file="$1"
  local id
  local chunk_dir
  local chunk_total
  local index
  local size
  local chunk

  id="$(upload_id)"
  chunk_dir="${downloads}/db-push-chunks-${id}"
  rm -rf "${chunk_dir}"
  mkdir -p "${chunk_dir}"
  trap 'rm -rf "${chunk_dir}"' RETURN

  split -b "${database_chunk_size}" -d -a 6 "${database_file}" "${chunk_dir}/"
  chunk_total="$(find "${chunk_dir}" -type f | wc -l | tr -d '[:space:]')"
  size="$(file_size "${database_file}")"

  if [ "${chunk_total}" -lt 1 ]; then
    echo "Database dump is empty; nothing to push." >&2
    exit 66
  fi

  index=0
  for chunk in "${chunk_dir}"/*; do
    echo "Uploading database chunk $((index + 1))/${chunk_total}..."
    upload_lifna -X POST \
      -F "upload_id=${id}" \
      -F "chunk_index=${index}" \
      -F "chunk_total=${chunk_total}" \
      -F "database_chunk=@${chunk}" \
      "${lifna_base_url}${api_path}/push/database/chunk" >/dev/null
    index=$((index + 1))
  done

  curl_lifna -X POST \
    -F "upload_id=${id}" \
    -F "chunk_total=${chunk_total}" \
    -F "size=${size}" \
    "${lifna_base_url}${api_path}/push/database/complete"

  rm -rf "${chunk_dir}"
  trap - RETURN
}

push_file_chunks() {
  local files_archive="$1"
  local id
  local chunk_dir
  local chunk_total
  local index
  local size
  local chunk

  id="$(upload_id)"
  chunk_dir="${downloads}/files-push-chunks-${id}"
  rm -rf "${chunk_dir}"
  mkdir -p "${chunk_dir}"
  trap 'rm -rf "${chunk_dir}"' RETURN

  split -b "${files_chunk_size}" -d -a 6 "${files_archive}" "${chunk_dir}/"
  chunk_total="$(find "${chunk_dir}" -type f | wc -l | tr -d '[:space:]')"
  size="$(file_size "${files_archive}")"

  if [ "${chunk_total}" -lt 1 ]; then
    echo "Files archive is empty; nothing to push." >&2
    exit 66
  fi

  index=0
  for chunk in "${chunk_dir}"/*; do
    echo "Uploading files chunk $((index + 1))/${chunk_total}..."
    upload_lifna -X POST \
      -F "upload_id=${id}" \
      -F "chunk_index=${index}" \
      -F "chunk_total=${chunk_total}" \
      -F "files_chunk=@${chunk}" \
      "${lifna_base_url}${api_path}/push/files/chunk" >/dev/null
    index=$((index + 1))
  done

  curl_lifna -X POST \
    -F "upload_id=${id}" \
    -F "chunk_total=${chunk_total}" \
    -F "size=${size}" \
    "${lifna_base_url}${api_path}/push/files/complete"

  rm -rf "${chunk_dir}"
  trap - RETURN
}

is_protected_environment() {
  local slug
  local type
  slug="$(printf '%s' "${lifna_environment}" | tr '[:upper:]' '[:lower:]')"
  type="$(printf '%s' "${lifna_environment_type}" | tr '[:upper:]' '[:lower:]')"

  case "${slug}" in
    main|live|prod|production) return 0 ;;
  esac

  case "${type}" in
    production|live|prod) return 0 ;;
  esac

  return 1
}

confirm_protected_push() {
  if ! is_protected_environment; then
    return 0
  fi

  local phrase="push ${lifna_site}/${lifna_environment}"
  local reply=""

  echo "This will upload your local database/files to protected Lifna environment ${lifna_site}/${lifna_environment}."
  echo "Type '${phrase}' to continue:"
  IFS= read -r reply

  if [ "${reply}" != "${phrase}" ]; then
    echo "Push cancelled." >&2
    exit 67
  fi
}

validate_tar_paths() {
  local archive="$1"

  tar -tzf "${archive}" | while IFS= read -r entry; do
    case "${entry}" in
      /*|../*|*/../*|..|*/..)
        echo "Unsafe path in Lifna files archive: ${entry}" >&2
        exit 1
        ;;
    esac
  done
}

case "${1:-status}" in
  info)
    require_context
    echo "${lifna_site}.${lifna_environment} @ ${lifna_base_url}"
    ;;
  auth)
    curl_lifna "${lifna_base_url}${api_path}" >/dev/null
    echo "Authenticated to Lifna as ${lifna_site}/${lifna_environment}."
    ;;
  login)
    require_context
    echo "Open Lifna and create a local access token for ${lifna_site}/${lifna_environment}:"
    echo "  ${lifna_base_url}/sites/${lifna_site}/export"
    ;;
  status)
    curl_lifna "${lifna_base_url}${api_path}"
    ;;
  spinup)
    post_lifna spinup
    ;;
  pause)
    post_lifna pause
    ;;
  open)
    require_context
    env_url="$(json_value environment.url)"
    if [ -n "${env_url}" ]; then
      echo "${env_url}"
    else
      curl_lifna "${lifna_base_url}${api_path}"
    fi
    ;;
  pull-db)
    mkdir -p "${downloads}"
    curl_lifna -L "${lifna_base_url}${api_path}/pull/database" -o "${downloads}/db.sql.gz"
    echo "Downloaded Lifna database to ${downloads}/db.sql.gz"
    ;;
  pull-files)
    mkdir -p "${downloads}"
    rm -rf "${downloads}/files"
    mkdir -p "${downloads}/files"
    curl_lifna -L "${lifna_base_url}${api_path}/pull/files" -o "${downloads}/files.tar.gz"
    validate_tar_paths "${downloads}/files.tar.gz"
    tar -xzf "${downloads}/files.tar.gz" -C "${downloads}/files"
    echo "Downloaded Lifna files to ${downloads}/files"
    ;;
  push-db)
    if [ ! -f "${downloads}/db.sql.gz" ]; then
      echo "DDEV did not provide ${downloads}/db.sql.gz for push." >&2
      exit 66
    fi
    confirm_protected_push
    push_database_chunks "${downloads}/db.sql.gz"
    ;;
  push-files)
    mkdir -p "${downloads}"
    files_dir=""
    for candidate in web/sites/default/files public_html/sites/default/files sites/default/files ${DDEV_FILES_DIRS:-}; do
      if [ -d "${candidate}" ]; then
        files_dir="${candidate}"
        break
      fi
    done

    if [ -z "${files_dir}" ]; then
      echo "No Drupal files directory found to push." >&2
      exit 66
    fi

    tar -czf "${downloads}/files-push.tar.gz" -C "$(dirname "${files_dir}")" "$(basename "${files_dir}")"
    validate_tar_paths "${downloads}/files-push.tar.gz"
    confirm_protected_push
    push_file_chunks "${downloads}/files-push.tar.gz"
    ;;
  *)
    echo "Unknown Lifna command: $1" >&2
    exit 64
    ;;
esac
SH;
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

ddev start
ddev composer install
ddev import-db --file="\${EXPORT_DIR}/\${DB_FILE}"

ddev drush updb -y
ddev drush cr

echo "Local copy ready: \$(ddev describe -j | sed -n 's/.*"primary_url":"\\([^"]*\\)".*/\\1/p')"
SH;
    }

    private function generateLocalDevReadme(Site $site, Environment $env, string $dbFile): string
    {
        $dbDriver = 'MariaDB';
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
- `.ddev/providers/lifna.yaml` for native `ddev pull lifna` and `ddev push lifna` data/files sync.
- `.ddev/commands/host/lifna` for `ddev lifna status`, `ddev lifna spinup`, `ddev lifna pause`, and `ddev lifna open`.
- `CLAUDE.md` and `AGENTS.md` so Claude Code and Codex start with the right Lifna/DDEV context.
- `lifna-export/code.tar.gz` with the Drupal codebase, excluding `vendor`, `.git`, DB files, and public files.
- `lifna-export/files.tar.gz` with `web/sites/default/files`.
- `lifna-export/{$dbFile}` with the {$dbDriver} database export.

## Lifna DDEV commands

- `ddev pull lifna` pulls the Lifna environment database and user files into DDEV.
- `ddev push lifna` pushes local database and user files back to the linked Lifna environment.
- `ddev lifna status` shows the linked environment.
- `ddev lifna spinup` starts or recreates the linked Lifna environment.
- `ddev lifna pause` pauses the linked Lifna environment.
- `ddev lifna open` prints the Lifna environment URL.

Code remains Git-first. These commands do not deploy local code.

Git remote: `{$repo}`

This archive can contain personal data. Keep it private, do not commit the export files, and delete it when you no longer need the local copy.
MD;
    }

    private function generateAgentContext(Site $site, Environment $env): string
    {
        $repo = $this->safeGitRemote($site->git_remote_url) ?: 'No external Git remote is connected in Lifna.';
        $phpVersion = $site->php_version ?: config('lifna.default_php_version', '8.4');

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

    private function ddevProjectType(Site $site): string
    {
        return str_starts_with((string) $site->drupal_version, '11') ? 'drupal11' : 'drupal10';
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
