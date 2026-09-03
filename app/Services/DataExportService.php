<?php

namespace App\Services;

use App\Models\DataExportRequest;
use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

class DataExportService
{
    public function __construct(private readonly SiteProvisioningService $provisioner) {}

    public function createExport(User $user, Site $site, Environment $env, string $type): DataExportRequest
    {
        $request = DataExportRequest::create([
            'user_id' => $user->id,
            'site_id' => $site->id,
            'environment_id' => $env->id,
            'type' => $type,
            'status' => 'processing',
            'expires_at' => now()->addHours(config('lifna.export_expiry_hours', 24)),
            'gdpr_warning_shown' => 'Acknowledged on ' . now()->toDateTimeString() . ' by user ' . $user->id,
        ]);

        try {
            $this->processExport($request, $site, $env);
        } catch (\Throwable $e) {
            $request->update(['status' => 'failed']);
            Log::error('Export failed', ['request_id' => $request->id, 'error' => $e->getMessage()]);
        }

        return $request->fresh();
    }

    private function processExport(DataExportRequest $request, Site $site, Environment $env): void
    {
        $basePath = config('lifna.exports_path') . '/' . $site->slug;
        @mkdir($basePath, 0750, true);

        $timestamp = now()->format('YmdHis');
        $extByType = [
            'site_db' => 'sql.gz',
            'site_files' => 'tar.gz',
            'site_code' => 'tar.gz',
            'full_site' => 'tar.gz',
            'local_dev_kit' => 'tar.gz',
        ];
        $ext = $extByType[$request->type] ?? 'tar.gz';
        $filePath = $basePath . '/export_' . $timestamp . '_' . $request->type . '.' . $ext;

        $result = match ($request->type) {
            'site_db' => $this->provisioner->dumpDatabase($env, $filePath),
            'site_files' => $this->provisioner->dumpFiles($env, $filePath),
            'site_code' => $this->provisioner->dumpCodebase($env, $filePath),
            'full_site' => $this->dumpFullSite($env, $filePath),
            'local_dev_kit' => $this->dumpLocalDevKit($site, $env, $filePath),
            default => ['success' => false, 'output' => 'Unknown export type'],
        };

        if (! $result['success']) {
            throw new \RuntimeException($result['output'] ?? 'Export failed');
        }

        if (file_exists($filePath)) {
            @chmod($filePath, 0600);
        }

        $request->update([
            'status' => 'ready',
            'file_path' => $filePath,
            'file_size' => file_exists($filePath) ? filesize($filePath) : 0,
            'download_token' => bin2hex(random_bytes(32)),
        ]);
    }

    /** Bundle DB + files + code into a single tarball with subfolders. */
    private function dumpFullSite(Environment $env, string $filePath): array
    {
        $tmp = sys_get_temp_dir() . '/lifna-export-' . uniqid();
        @mkdir($tmp, 0700, true);

        $db = $this->provisioner->dumpDatabase($env, $tmp . '/db.sql.gz');
        if (! $db['success']) {
            return $db;
        }
        $files = $this->provisioner->dumpFiles($env, $tmp . '/files.tar.gz');
        if (! $files['success']) {
            return $files;
        }
        $code = $this->provisioner->dumpCodebase($env, $tmp . '/code.tar.gz');
        if (! $code['success']) {
            return $code;
        }

        $tar = new Process(['tar', '-czf', $filePath, '-C', $tmp, '.']);
        $tar->setTimeout(600);
        $tar->run();

        @unlink($tmp . '/db.sql.gz');
        @unlink($tmp . '/files.tar.gz');
        @unlink($tmp . '/code.tar.gz');
        @rmdir($tmp);

        return [
            'success' => $tar->isSuccessful(),
            'output' => $tar->getErrorOutput(),
            'exit_code' => $tar->getExitCode() ?? 1,
        ];
    }

    private function dumpLocalDevKit(Site $site, Environment $env, string $filePath): array
    {
        $tmp = sys_get_temp_dir() . '/lifna-local-dev-kit-' . uniqid();
        $assetsPath = $tmp . '/lifna-export';
        @mkdir($assetsPath, 0700, true);

        $dbFile = 'database.sql.gz';
        $exports = [
            'database' => fn (): array => $this->provisioner->dumpDatabase($env, $assetsPath . '/' . $dbFile),
            'files' => fn (): array => $this->provisioner->dumpFiles($env, $assetsPath . '/files.tar.gz'),
            'code' => fn (): array => $this->provisioner->dumpCodebase($env, $assetsPath . '/code.tar.gz'),
        ];

        foreach ($exports as $name => $export) {
            $result = $export();

            if (! $result['success']) {
                File::deleteDirectory($tmp);

                return [
                    'success' => false,
                    'output' => "Could not export {$name}: " . ($result['output'] ?? 'Export failed'),
                    'exit_code' => $result['exit_code'] ?? 1,
                ];
            }
        }

        @mkdir($tmp . '/.ddev', 0700, true);
        @mkdir($tmp . '/.ddev/commands/host', 0700, true);
        @mkdir($tmp . '/.ddev/lifna', 0700, true);
        @mkdir($tmp . '/.ddev/providers', 0700, true);
        @mkdir($tmp . '/.lifna', 0700, true);
        file_put_contents($tmp . '/.lifna/environment.json', $this->generateLifnaManifest($site, $env, $dbFile));
        file_put_contents($tmp . '/.ddev/config.yaml', $this->generateDdevConfig($site, $env));
        file_put_contents($tmp . '/.ddev/providers/lifna.yaml', $this->generateDdevProvider());
        file_put_contents($tmp . '/README.md', $this->generateLocalDevReadme($site, $env, $dbFile));

        $agentContext = $this->generateAgentContext($site, $env);
        file_put_contents($tmp . '/CLAUDE.md', $agentContext);
        file_put_contents($tmp . '/AGENTS.md', $agentContext);

        $ddevCommandPath = $tmp . '/.ddev/commands/host/lifna';
        file_put_contents($ddevCommandPath, $this->generateDdevLifnaCommand());
        @chmod($ddevCommandPath, 0750);

        $clientPath = $tmp . '/.ddev/lifna/client.sh';
        file_put_contents($clientPath, $this->generateDdevLifnaClient());
        @chmod($clientPath, 0750);

        $setupPath = $tmp . '/lifna-local-setup.sh';
        file_put_contents($setupPath, $this->generateLocalSetupScript($site, $dbFile));
        @chmod($setupPath, 0750);

        $tar = new Process(['tar', '-czf', $filePath, '-C', $tmp, '.']);
        $tar->setTimeout(1200);
        $tar->run();

        File::deleteDirectory($tmp);

        return [
            'success' => $tar->isSuccessful(),
            'output' => $tar->getErrorOutput(),
            'exit_code' => $tar->getExitCode() ?? 1,
        ];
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
                'git_remote_url' => $site->git_remote_url,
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
        $repo = $site->git_remote_url ?: 'Not connected to an external Git remote';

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
        $repo = $site->git_remote_url ?: 'No external Git remote is connected in Lifna.';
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

    public function getDownloadResponse(DataExportRequest $request): \Symfony\Component\HttpFoundation\BinaryFileResponse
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

        $response = response()->download($request->file_path);
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');

        return $response;
    }

    public function expireOldExports(): int
    {
        $count = 0;
        DataExportRequest::where('expires_at', '<', now())
            ->where('status', 'ready')
            ->each(function ($req) use (&$count): void {
                if ($req->file_path && file_exists($req->file_path)) {
                    @unlink($req->file_path);
                }
                $req->update(['status' => 'expired']);
                $count++;
            });

        return $count;
    }
}
