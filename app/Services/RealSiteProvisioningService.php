<?php

namespace App\Services;

use App\Models\Action;
use App\Models\Environment;
use App\Models\EnvironmentWorker;
use App\Models\Site;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/**
 * Real provisioning service: launches Drupal containers via the host Docker socket.
 *
 * Each environment becomes one container running the lifna/drupal-runner image.
 * Traefik labels make it routable at <env-host>.<site-slug>.<domain>.
 * Drupal codebases live in named volumes, with tenant databases in per-site MariaDB sidecars.
 */
class RealSiteProvisioningService extends SiteProvisioningService
{
    /** Container name both Traefik compose files give the router. */
    public const string ROUTER_CONTAINER = 'lifna-traefik';

    /** @var array<int, true> */
    private array $isolatedSites = [];

    /**
     * Swaps the code tree for a release streamed on stdin. The old tree moves aside
     * first so a failed swap can be put back; data paths then move from the old tree
     * into the new one, which is a rename on the same volume, never a copy.
     */
    private const string RELEASE_ACTIVATION_SCRIPT = <<<'SH'
root="$1"
incoming="$root/.lifna-release-incoming"
previous="$root/.lifna-release-previous"
fail() { echo "$1" >&2; exit 1; }
others() { find "$root" -mindepth 1 -maxdepth 1 ! -name .lifna-release-incoming ! -name .lifna-release-previous "$@"; }

[ -e "$previous" ] && fail "An earlier release activation did not finish: $previous still holds the old code and data. Restore it before deploying again."
rm -rf "$incoming"
mkdir -p "$incoming" || fail "Could not create the release staging directory."
tar -xzf - -C "$incoming" --no-same-owner || { rm -rf "$incoming"; fail "The release archive could not be extracted. Nothing changed."; }
found=0
for f in composer.json index.php web/index.php public_html/index.php docroot/index.php; do [ -f "$incoming/$f" ] && found=1; done
[ "$found" = 1 ] || { rm -rf "$incoming"; fail "The release has no composer.json or index.php, so it was not activated. Nothing changed."; }
chown -R www-data:www-data "$incoming" 2>/dev/null || echo "Warning: could not hand the release files to www-data."

mkdir "$previous" || { rm -rf "$incoming"; fail "Could not set the current code aside. Nothing changed."; }
if ! others -exec mv -t "$previous" {} +; then
    find "$previous" -mindepth 1 -maxdepth 1 -exec mv -t "$root" {} +
    rmdir "$previous"; rm -rf "$incoming"
    fail "Could not set the current code aside. Nothing changed."
fi
if ! find "$incoming" -mindepth 1 -maxdepth 1 -exec mv -t "$root" {} +; then
    others -exec rm -rf {} +
    find "$previous" -mindepth 1 -maxdepth 1 -exec mv -t "$root" {} +
    rmdir "$previous"; rm -rf "$incoming"
    fail "Could not move the release into place. The previous code was put back."
fi
rmdir "$incoming"

status=0
keep() {
    [ -e "$previous/$1" ] || [ -L "$previous/$1" ] || return 0
    rm -rf "$root/$1" && mkdir -p "$(dirname "$root/$1")" && mv "$previous/$1" "$root/$1" || status=1
}
keep_if_missing() { [ -e "$root/$1" ] || keep "$1"; }

for p in .git db private private_files backups .env; do keep "$p"; done
for p in "$previous"/.env.* "$previous"/.lifna-*; do
    [ -e "$p" ] || continue
    case "${p##*/}" in .env.example|.env.dist|.env.sample) continue ;; esac
    keep "${p#"$previous"/}"
done
for sites in "$previous"/sites "$previous"/*/sites; do
    [ -d "$sites" ] || continue
    for site in "$sites"/*/; do
        [ -d "$site" ] || continue
        rel="${site#"$previous"/}"; rel="${rel%/}"
        keep "$rel/files"
        keep "$rel/private"
        keep "$rel/settings.local.php"
        keep "$rel/lifna.settings.php"
        keep_if_missing "$rel/settings.php"
        keep_if_missing "$rel/services.yml"
    done
done

[ "$status" = 0 ] || fail "The release is live, but some uploaded files or settings could not be moved back from $previous. It was kept; restore it before deploying again."
rm -rf "$previous"
echo "Release activated."
SH;

    public function provisionSite(Site $site): bool
    {
        Log::info("[REAL] Provisioning site: {$site->slug}");
        $this->ensureNetwork();

        return true;
    }

    public function createEnvironment(Site $site, Environment $env): bool
    {
        $container = $this->containerName($site, $env);
        $volume = $this->volumeName($site, $env);
        $host = $this->hostnameFor($site, $env);

        Log::info("[REAL] Creating environment container {$container} for {$host}");

        $usesGitImport = in_array($site->type, ['github', 'gitlab'], true) && filled($site->git_remote_url);
        // Only a first clone needs a credential up front; with the GitHub App this
        // also links the site to its installation.
        $gitToken = $usesGitImport && $site->type === 'github' && blank($env->server_path)
            ? app(GitHubService::class)->siteToken($site)
            : null;

        if ($site->type === 'github' && filled($site->git_remote_url) && blank($env->server_path) && blank($gitToken)) {
            $message = 'GitHub token missing. Reconnect GitHub and retry provisioning.';
            $env->update(['status' => 'failed', 'health_message' => $message]);
            Log::error("[REAL] {$message}", ['site' => $site->slug, 'environment' => $env->slug]);

            return false;
        }

        $env->update(['health_message' => null]);

        $this->ensureNetwork();
        $this->dockerRm($container);

        $this->ensureVolume($volume);

        $mirror = app(TenantGitMirror::class);
        if ($usesGitImport) {
            $primed = $mirror->prime($env, $volume, $this->runnerImageFor($env));
            if (! $primed['success']) {
                $message = 'Could not fetch the git repository: ' . trim($this->sanitiseLogOutput($primed['output']));
                if (blank($env->server_path)) {
                    $env->update(['status' => 'failed', 'health_message' => substr($message, 0, 480)]);
                    Log::error("[REAL] {$message}", ['site' => $site->slug, 'environment' => $env->slug]);

                    return false;
                }
                // Existing checkouts still boot; deploys will surface the fetch error.
                Log::warning("[REAL] {$message}", ['site' => $site->slug, 'environment' => $env->slug]);
            }
        }

        $spec = $this->runtimeSpec($site, $env);
        $args = [
            LocalDocker::binary(), 'run', '-d',
            '--name', $container,
            '--restart', 'unless-stopped',
            '--network', $this->siteNetwork($site),
            ...$this->environmentLimitArgs(),
        ];
        foreach ($spec['labels'] as $key => $value) {
            $args[] = '--label';
            $args[] = "{$key}={$value}";
        }
        $args[] = '-v';
        $args[] = "{$volume}:/var/www/html";
        foreach ($spec['env'] as $key => $value) {
            $args[] = '-e';
            $args[] = $key . '=' . $value;
        }

        // Git imports clone from the credential-free mirror; the token never
        // enters the tenant container (see TenantGitMirror).
        if ($usesGitImport) {
            $args[] = '-v';
            $args[] = $mirror->volumeFor($volume) . ':' . TenantGitMirror::MIRROR_PATH . ':ro';
            $args[] = '-e';
            $args[] = 'LIFNA_GIT_MIRROR=' . TenantGitMirror::MIRROR_PATH;
            $args[] = '-e';
            $args[] = 'LIFNA_GIT_URL=' . TenantGitMirror::remoteUrl($site);
            $args[] = '-e';
            $args[] = 'LIFNA_GIT_BRANCH=' . ($env->branch ?: $site->git_default_branch);
        }

        $args[] = $this->runnerImageFor($env);

        $result = $this->runProcess($args, timeout: 90);

        if (! $result['success']) {
            $message = "Failed to start Docker container {$container}: " . trim((string) $result['output']);
            $env->update(['status' => 'failed', 'health_message' => $message]);
            Log::error("[REAL] {$message}");

            return false;
        }

        $env->update([
            'server_path' => $volume,
            'url' => $this->urlFor($host),
        ]);

        // Sidecars + lifna.settings.php for optional services (Redis, email).
        // Done after the main container is up so we can `docker exec` the file in.
        $this->ensureSidecars($site, $env);
        $this->ensureMariadbDatabaseAndUser($site, $env);
        $docroot = $this->waitForDrupalDocroot($container, attempts: 120, sleepSeconds: 5);
        if ($docroot === null) {
            $logs = $this->containerLogs($container);
            $message = "Container {$container} did not create a Drupal document root. " . $logs;
            $env->update(['status' => 'failed', 'health_message' => substr($message, 0, 4000)]);
            Log::error("[REAL] {$message}");

            return false;
        }
        $this->rememberDrupalDocroot($env, $docroot);
        $this->waitForContainerPath($container, "{$docroot}/sites/default", attempts: 30, sleepSeconds: 2);
        $this->writeLifnaSettings($env, $docroot);

        // Regenerate Traefik routes (file provider) so this env is reachable.
        app(TraefikRouter::class)->regenerate();

        // Wait for first-boot bootstrap (composer create-project + Apache ready).
        $healthy = $this->waitForHealthy($container, attempts: 180, sleepSeconds: 5);
        if (! $healthy) {
            $logs = $this->containerLogs($container);
            $message = "Container {$container} did not become healthy. " . $logs;
            $env->update(['status' => 'failed', 'health_message' => substr($message, 0, 4000)]);
            Log::error("[REAL] {$message}");
        } else {
            $this->syncWorkers($env);
        }

        return $healthy;
    }

    /**
     * The container a host runs for an environment: name, volume, image, labels and env vars.
     * Pure, with no Docker calls, so a Pod can be given the same container Core would run locally.
     *
     * @return array{container: string, volume: string, image: string, url: string, labels: array<string, string>, env: array<string, string>}
     */
    public function runtimeSpec(Site $site, Environment $env): array
    {
        $container = $this->containerName($site, $env);
        $host = $this->hostnameFor($site, $env);
        $url = $this->urlFor($host);

        $vars = [
            'LIFNA_SITE_NAME' => (string) $site->name,
            'LIFNA_SITE_URL' => $url,
            'LIFNA_PHP_VERSION' => $this->phpVersionFor($env),
            'LIFNA_ENVIRONMENT_TYPE' => (string) $env->type,
            'LIFNA_REDIS_ENABLED' => $site->redis_enabled ? '1' : '0',
            'LIFNA_EMAIL_SENDING_ENABLED' => $site->email_sending_enabled ? '1' : '0',
            'LIFNA_HIDE_FROM_SEARCH_ENGINES' => $site->hide_from_search_engines ? '1' : '0',
            'LIFNA_ACCESS_ALLOWED_IPS' => implode(',', $site->accessAllowedIps()),
            // Drush respects DRUSH_OPTIONS_URI as a global --uri flag, so `drush uli`
            // renders the real env URL instead of "default".
            'DRUSH_OPTIONS_URI' => $url,
            'LIFNA_DRUPAL_PACKAGE' => $site->starterPackage(),
            'LIFNA_DRUPAL_VERSION' => $site->starterVersion(),
            'LIFNA_ADMIN_USER' => 'admin',
            'LIFNA_ADMIN_PASS' => $this->generateAdminPassword($env),
            'LIFNA_ADMIN_EMAIL' => 'admin@lifna.local',
            'LIFNA_AUTO_INSTALL' => '0',
            'LIFNA_INSTALL_PROFILE' => $site->starterInstallProfile(),
            'LIFNA_MEILISEARCH_ENABLED' => $site->meilisearch_enabled ? '1' : '0',
        ];
        // Named as the Meilisearch Drupal docs name them, and set before user vars so a
        // site can point at its own Meilisearch Cloud instance instead.
        if ($site->meilisearch_enabled) {
            $vars['MEILISEARCH_URL'] = $this->meilisearchUrlFor($env);
            $vars['MEILISEARCH_API_KEY'] = $env->ensureMeilisearchMasterKey();
        }
        $vars['LIFNA_RABBITMQ_ENABLED'] = $site->rabbitmq_enabled ? '1' : '0';
        // Set before user vars so a site can point at its own broker (e.g. CloudAMQP) instead.
        if ($site->rabbitmq_enabled) {
            $vars += [
                'RABBITMQ_HOST' => $this->rabbitmqContainerNameFor($env),
                'RABBITMQ_PORT' => '5672',
                'RABBITMQ_USER' => self::RABBITMQ_USER,
                'RABBITMQ_PASSWORD' => $env->ensureRabbitmqPassword(),
                'RABBITMQ_VHOST' => '/',
                'RABBITMQ_URL' => $this->rabbitmqUrlFor($env),
            ];
        }
        // The same names Laravel Cloud injects, so modules and scripts that talk to Resend
        // directly find the site's own domain-limited key. Set before user vars so they win.
        if ($site->sendsThroughRelay()) {
            $vars['MAIL_FROM_ADDRESS'] = $site->relayFromAddress();
            $vars['MAIL_FROM_NAME'] = $site->relayFromName();
            $resendKey = $site->getResendApiKeyDecrypted();
            if ($resendKey !== null) {
                $vars['RESEND_API_KEY'] = $resendKey;
            }
        }
        foreach (app(SiteIntegrationService::class)->containerEnv($site, $env) as $key => $value) {
            $vars[$key] = $value;
        }
        // User-defined env vars, resolved site → parent envs → self; later layers override.
        foreach ($env->resolvedEnvVars() as $key => $value) {
            $vars[(string) $key] = (string) $value;
        }

        return [
            'container' => $container,
            'volume' => $this->volumeName($site, $env),
            'image' => $this->runnerImageFor($env),
            'url' => $url,
            'labels' => [
                'traefik.enable' => 'true',
                "traefik.http.routers.{$container}.rule" => "Host(`{$host}`)",
                "traefik.http.routers.{$container}.entrypoints" => 'websecure',
                "traefik.http.routers.{$container}.tls" => 'true',
                "traefik.http.routers.{$container}.tls.certresolver" => 'letsencrypt',
                "traefik.http.services.{$container}.loadbalancer.server.port" => '80',
                'lifna.site' => (string) $site->slug,
                'lifna.site_id' => (string) $site->id,
                'lifna.environment' => (string) $env->slug,
                'lifna.environment_id' => (string) $env->id,
            ],
            'env' => $vars,
        ];
    }

    public function resumeEnvironment(Site $site, Environment $env): array
    {
        $container = $this->containerName($site, $env);
        $inspect = $this->runProcess([
            LocalDocker::binary(), 'inspect', '--format', '{{.State.Status}}', $container,
        ], timeout: 5);

        if (! $inspect['success']) {
            $created = $this->createEnvironment($site, $env);

            return [
                'success' => $created,
                'output' => $created ? "Created {$container}" : ($env->health_message ?: "Failed to create {$container}"),
                'exit_code' => $created ? 0 : 1,
            ];
        }

        $this->ensureNetwork();
        $this->ensureSidecars($site, $env);
        $this->ensureMariadbDatabaseAndUser($site, $env);

        $start = $this->runProcess([LocalDocker::binary(), 'start', $container], timeout: 60);
        if (! $start['success']) {
            return $start;
        }

        $docroot = $this->waitForDrupalDocroot($container, attempts: 60, sleepSeconds: 2)
            ?? $this->storedDrupalDocroot($env)
            ?? '/var/www/html/web';
        $this->rememberDrupalDocroot($env, $docroot);
        $this->waitForContainerPath($container, "{$docroot}/sites/default", attempts: 30, sleepSeconds: 2);
        $this->writeLifnaSettings($env, $docroot);
        app(TraefikRouter::class)->regenerate();

        $healthy = $this->waitForHealthy($container, attempts: 90, sleepSeconds: 2);
        if ($healthy) {
            $this->syncWorkers($env);
        }

        return [
            'success' => $healthy,
            'output' => $healthy ? "Started {$container}" : "Container {$container} did not become healthy.",
            'exit_code' => $healthy ? 0 : 1,
        ];
    }

    public function pauseEnvironment(Environment $env): array
    {
        $this->removeWorkers($env);
        $container = $this->containerName($env->site, $env);
        $inspect = $this->runProcess([
            LocalDocker::binary(), 'inspect', '--format', '{{.Id}}', $container,
        ], timeout: 5);

        if (! $inspect['success']) {
            if (! str_contains(strtolower((string) $inspect['output']), 'no such object') && ! str_contains(strtolower((string) $inspect['output']), 'no such container')) {
                return $inspect;
            }

            return ['success' => true, 'output' => "{$container} is not running.", 'exit_code' => 0];
        }

        $stopped = $this->runProcess([LocalDocker::binary(), 'stop', $container], timeout: 90);
        // A paused environment shouldn't keep its search engine's memory reserved.
        $this->runProcess([LocalDocker::binary(), 'stop', $this->meilisearchContainerNameFor($env)], timeout: 30);
        $this->runProcess([LocalDocker::binary(), 'stop', $this->rabbitmqContainerNameFor($env)], timeout: 30);

        return $stopped;
    }

    /**
     * Start Redis / MariaDB sidecars on the site's docker network if enabled.
     * Idempotent — `docker run` after a check, so re-runs are no-ops.
     */
    private function ensureSidecars(Site $site, Environment $env): void
    {
        if ($site->redis_enabled) {
            $this->secureRedisSidecar($site);
        }

        $this->dockerRm($this->legacySolrContainerName($site, $env));

        if ($site->meilisearch_enabled) {
            $this->ensureMeilisearchSidecar($site, $env);
        } else {
            $this->removeMeilisearchSidecar($env);
        }

        if ($site->rabbitmq_enabled) {
            $this->ensureRabbitmqSidecar($site, $env);
        } else {
            $this->removeRabbitmqSidecar($env);
        }

        if ($site->usesMariadb()) {
            $this->ensureMariadbSidecar($site);
            // After the sidecar is up, ensure the env's DB + user exist.
            // (Environment passed to createEnvironment isn't available here;
            // this method runs first, then writeMariadbDatabaseAndUser is called
            // from createEnvironment with $env in scope.)
        }
    }

    /**
     * Bring up the per-site MariaDB sidecar (lifna-{slug}-db). The persistent
     * volume includes sites.id so same-slug recreated sites never inherit data.
     * Root pwd is generated lazily and stored encrypted on the Site.
     */
    /**
     * Run the site's Redis sidecar with a per-site password. Sites that are not yet on their own
     * network share lifna-net, where an unauthenticated Redis is open to any other site's PHP.
     *
     * @return array{success: bool, output: string, exit_code: int}
     */
    public function secureRedisSidecar(Site $site): array
    {
        if (! $site->redis_enabled) {
            return ['success' => true, 'output' => 'Redis is not enabled for this site.', 'exit_code' => 0];
        }

        $name = 'lifna-' . $site->slug . '-redis';
        $password = $site->ensureRedisPassword();
        $check = $this->runProcess([LocalDocker::binary(), 'inspect', '--format', '{{ index .Config.Labels "lifna.redis_auth" }}', $name], timeout: 5);
        if ($check['success'] && trim($check['output']) === '1') {
            return ['success' => true, 'output' => "{$name} already requires a password.", 'exit_code' => 0];
        }

        $upgrading = $check['success'];
        $image = config()->string('lifna.redis.image');
        // The image is pulled before the old sidecar is touched, so a registry outage or a bad
        // reference leaves the site on its working cache.
        $pull = $this->runProcess([LocalDocker::binary(), 'pull', '-q', $image], timeout: 300);
        if (! $pull['success'] && ! $this->runProcess([LocalDocker::binary(), 'image', 'inspect', $image], timeout: 10)['success']) {
            return ['success' => false, 'output' => "Could not pull {$image}; {$name} was left as it is. " . trim($pull['output']), 'exit_code' => 1];
        }

        $previous = $name . '--prev';
        if ($upgrading) {
            $this->dockerRm($previous);
            $this->runProcess([LocalDocker::binary(), 'stop', $name], timeout: 30);
            $rename = $this->runProcess([LocalDocker::binary(), 'rename', $name, $previous], timeout: 10);
            if (! $rename['success']) {
                $this->runProcess([LocalDocker::binary(), 'start', $name], timeout: 30);

                return $rename;
            }
        }

        $run = $this->runProcess([
            LocalDocker::binary(), 'run', '-d',
            '--name', $name, '--restart', 'unless-stopped', '--network', $this->siteNetwork($site),
            '--security-opt', 'no-new-privileges', '--pull=never',
            '--label', "lifna.site={$site->slug}", '--label', "lifna.site_id={$site->id}", '--label', 'lifna.role=redis',
            '--label', 'lifna.redis_auth=1', '--label', "lifna.redis_image={$image}",
            $image,
            'redis-server', '--requirepass', $password,
        ], timeout: 30);
        if ($run['success'] && ! $this->redisAnswers($name, $password)) {
            $run = ['success' => false, 'output' => "{$name} started but did not answer an authenticated PING.", 'exit_code' => 1];
        }
        if (! $run['success']) {
            $this->dockerRm($name);
            if ($upgrading) {
                $this->runProcess([LocalDocker::binary(), 'rename', $previous, $name], timeout: 10);
                $this->runProcess([LocalDocker::binary(), 'start', $name], timeout: 30);
                $run['output'] = trim($run['output'] . "\nRestored the previous {$name}.");
            }

            return $run;
        }
        if ($upgrading) {
            $this->dockerRm($previous);
        }

        $output = [$upgrading ? "Recreated {$name} with a password." : "Started {$name} with a password."];
        if ($upgrading) {
            // Running environments still hold settings without the password; rewrite them now so
            // the cache outage is the few seconds between the two steps, not until the next deploy.
            foreach (Environment::where('site_id', $site->id)->get() as $env) {
                $live = $this->runProcess([LocalDocker::binary(), 'inspect', '--format', '{{.State.Running}}', $this->containerName($site, $env)], timeout: 5);
                if (! $live['success']) {
                    continue;
                }
                if (trim($live['output']) !== 'true') {
                    continue;
                }
                $this->restoreManagedRuntimeSettings($env);
                $output[] = "Rewrote Redis settings for {$env->slug}.";
            }
        }

        return ['success' => true, 'output' => implode("\n", $output), 'exit_code' => 0];
    }

    protected int $redisHealthAttempts = 20;

    protected int $redisHealthDelayMs = 500;

    private function redisAnswers(string $name, string $password): bool
    {
        for ($i = 0; $i < $this->redisHealthAttempts; $i++) {
            // -e with no value copies REDISCLI_AUTH from this process, keeping the password out of argv.
            $ping = $this->runProcess([LocalDocker::binary(), 'exec', '-e', 'REDISCLI_AUTH', $name, 'redis-cli', 'ping'], timeout: 5, env: ['REDISCLI_AUTH' => $password]);
            if ($ping['success'] && trim($ping['output']) === 'PONG') {
                return true;
            }
            usleep($this->redisHealthDelayMs * 1000);
        }

        return false;
    }

    /**
     * Run the environment's own Meilisearch (lifna-{site}-{env}-meilisearch) with its own
     * master key and volume. Per environment, not per site, so reindexing a preview never
     * overwrites production's index. No published port: only containers on the network reach it.
     *
     * @return array{success: bool, output: string, exit_code: int}
     */
    public function ensureMeilisearchSidecar(Site $site, Environment $env): array
    {
        $name = $this->meilisearchContainerNameFor($env);
        $image = config()->string('lifna.meilisearch.image');
        $check = $this->runProcess([LocalDocker::binary(), 'inspect', '--format', '{{ index .Config.Labels "lifna.meilisearch_image" }}', $name], timeout: 5);
        $memory = config()->string('lifna.meilisearch.memory');
        if ($check['success'] && trim($check['output']) === $image) {
            // A changed limit reaches a running search engine without a restart. One that can't change keeps the old limit.
            $this->runProcess([LocalDocker::binary(), 'update', '--memory', $memory, '--memory-swap', $memory, $name], timeout: 30);

            return $this->runProcess([LocalDocker::binary(), 'start', $name], timeout: 30);
        }
        if ($check['success']) {
            $this->dockerRm($name);
        }

        $volume = $this->meilisearchVolumeNameFor($env);
        $this->ensureVolume($volume);

        return $this->runProcess([
            LocalDocker::binary(), 'run', '-d',
            '--name', $name, '--restart', 'unless-stopped', '--network', $this->siteNetwork($site),
            '--security-opt', 'no-new-privileges',
            '--memory', $memory, '--memory-swap', $memory,
            '--label', "lifna.site={$site->slug}", '--label', "lifna.site_id={$site->id}",
            '--label', "lifna.environment={$env->slug}", '--label', "lifna.environment_id={$env->id}",
            '--label', 'lifna.role=meilisearch', '--label', "lifna.meilisearch_image={$image}",
            '-v', "{$volume}:/meili_data",
            ...$this->meilisearchEnvArgs($env),
            $image,
        ], timeout: 60);
    }

    /** @return list<string> */
    private function meilisearchEnvArgs(Environment $env): array
    {
        $args = [];
        foreach ($this->meilisearchEnv($env) as $key => $value) {
            $args[] = '-e';
            $args[] = "{$key}={$value}";
        }

        return $args;
    }

    /**
     * MEILI_UPGRADE_DB lets a bumped image migrate the existing index in place instead of
     * refusing to start, so changing LIFNA_MEILISEARCH_IMAGE doesn't need a dump and import.
     *
     * @return array<string, string>
     */
    public function meilisearchEnv(Environment $env): array
    {
        return [
            'MEILI_ENV' => 'production',
            'MEILI_MASTER_KEY' => $env->ensureMeilisearchMasterKey(),
            'MEILI_HTTP_ADDR' => '0.0.0.0:7700',
            'MEILI_DB_PATH' => '/meili_data/data.ms',
            'MEILI_NO_ANALYTICS' => 'true',
            'MEILI_MAX_INDEXING_MEMORY' => config()->string('lifna.meilisearch.max_indexing_memory'),
            'MEILI_UPGRADE_DB' => 'true',
        ];
    }

    /** Turning the add-on off frees the disk too; the index is rebuilt from Drupal if it's turned back on. */
    private function removeMeilisearchSidecar(Environment $env): void
    {
        $this->dockerRm($this->meilisearchContainerNameFor($env));
        $this->runProcess([LocalDocker::binary(), 'volume', 'rm', '-f', $this->meilisearchVolumeNameFor($env)], timeout: 30);
    }

    /**
     * Run the environment's own RabbitMQ (lifna-{site}-{env}-rabbitmq), like Meilisearch: per
     * environment so a preview's workers never consume production's messages, and no published
     * port. The fixed hostname matters: RabbitMQ keeps its data under rabbit@<hostname>, so a
     * recreated container with Docker's random hostname would come up with an empty broker.
     *
     * @return array{success: bool, output: string, exit_code: int}
     */
    public function ensureRabbitmqSidecar(Site $site, Environment $env): array
    {
        $name = $this->rabbitmqContainerNameFor($env);
        $image = config()->string('lifna.rabbitmq.image');
        $check = $this->runProcess([LocalDocker::binary(), 'inspect', '--format', '{{ index .Config.Labels "lifna.rabbitmq_image" }}', $name], timeout: 5);
        if ($check['success'] && trim($check['output']) === $image) {
            return $this->runProcess([LocalDocker::binary(), 'start', $name], timeout: 30);
        }
        if ($check['success']) {
            $this->dockerRm($name);
        }

        $volume = $this->rabbitmqVolumeNameFor($env);
        $this->ensureVolume($volume);
        $envArgs = [];
        foreach ($this->rabbitmqEnv($env) as $key => $value) {
            $envArgs[] = '-e';
            $envArgs[] = "{$key}={$value}";
        }

        return $this->runProcess([
            LocalDocker::binary(), 'run', '-d',
            '--name', $name, '--hostname', 'rabbitmq', '--restart', 'unless-stopped', '--network', config('lifna.docker.network'),
            '--memory', config()->string('lifna.rabbitmq.memory'),
            '--label', "lifna.site={$site->slug}", '--label', "lifna.site_id={$site->id}",
            '--label', "lifna.environment={$env->slug}", '--label', "lifna.environment_id={$env->id}",
            '--label', 'lifna.role=rabbitmq', '--label', "lifna.rabbitmq_image={$image}",
            '-v', "{$volume}:/var/lib/rabbitmq",
            ...$envArgs,
            $image,
        ], timeout: 60);
    }

    /**
     * RabbitMQ sizes its memory alarm from the host's RAM, not the container's limit, so without
     * the override it would be OOM-killed long before it starts pushing back on publishers.
     *
     * @return array<string, string>
     */
    public function rabbitmqEnv(Environment $env): array
    {
        return [
            'RABBITMQ_DEFAULT_USER' => self::RABBITMQ_USER,
            'RABBITMQ_DEFAULT_PASS' => $env->ensureRabbitmqPassword(),
            'RABBITMQ_SERVER_ADDITIONAL_ERL_ARGS' => '-rabbit total_memory_available_override_value ' . self::memoryBytes(config()->string('lifna.rabbitmq.memory')),
        ];
    }

    /** Docker's --memory notation (512m, 1g) in bytes. */
    public static function memoryBytes(string $limit): int
    {
        if (! preg_match('/^(\d+)([bkmg]?)$/i', trim($limit), $m)) {
            throw new \InvalidArgumentException("Memory limit {$limit} must look like 512m or 1g.");
        }

        return (int) $m[1] * match (strtolower($m[2])) {
            'k' => 1024,
            'm' => 1024 ** 2,
            'g' => 1024 ** 3,
            default => 1,
        };
    }

    /** Turning the add-on off drops any messages still queued, like Meilisearch drops its index. */
    private function removeRabbitmqSidecar(Environment $env): void
    {
        $this->dockerRm($this->rabbitmqContainerNameFor($env));
        $this->runProcess([LocalDocker::binary(), 'volume', 'rm', '-f', $this->rabbitmqVolumeNameFor($env)], timeout: 30);
    }

    private function ensureMariadbSidecar(Site $site): void
    {
        $name = 'lifna-' . $site->slug . '-db';
        $volume = $this->mariadbVolumeName($site);
        $check = $this->runProcess([LocalDocker::binary(), 'inspect', '--format', '{{ with index .Config.Labels "lifna.site_id" }}{{ . }}{{ end }}', $name], timeout: 5);
        if ($check['success']) {
            $containerSiteId = trim((string) $check['output']);
            if ($containerSiteId === (string) $site->id) {
                return;
            }

            $usesLegacyVolume = $this->siteUsesLegacyEnvironmentVolumes($site);
            if ($containerSiteId === '' && $usesLegacyVolume && $site->getDbRootPasswordDecrypted()) {
                return;
            }

            $this->dockerRm($name);
        }
        if (! $site->getDbRootPasswordDecrypted()) {
            $site->db_root_password = bin2hex(random_bytes(24));
            $site->save();
        }
        $this->ensureVolume($volume);
        $this->runProcess([
            LocalDocker::binary(), 'run', '-d',
            '--name', $name, '--restart', 'unless-stopped', '--network', $this->siteNetwork($site),
            '--security-opt', 'no-new-privileges',
            '--label', "lifna.site={$site->slug}", '--label', "lifna.site_id={$site->id}", '--label', 'lifna.role=mariadb',
            '-v', "{$volume}:/var/lib/mysql",
            '-e', 'MARIADB_ROOT_PASSWORD=' . $site->getDbRootPasswordDecrypted(),
            '-e', 'MARIADB_AUTO_UPGRADE=1',
            config('lifna.mariadb.image', 'mariadb:11'),
        ], timeout: 60);
        // Wait for mysql to accept connections (mariadb takes ~5-15s on first run).
        for ($i = 0; $i < 30; $i++) {
            sleep(2);
            $ping = $this->runProcess([
                LocalDocker::binary(), 'exec', $name,
                'mariadb-admin', 'ping', '-h', '127.0.0.1', '-uroot', '-p' . $site->getDbRootPasswordDecrypted(),
            ], timeout: 5);
            if ($ping['success']) {
                return;
            }
        }
        Log::warning("MariaDB sidecar {$name} did not become ready within 60s");
    }

    /**
     * Create (idempotently) the per-env database + user on the site's MariaDB sidecar.
     * Generates a random per-env password the first time and stores it encrypted on
     * the Environment so subsequent restarts use the same credential.
     */
    private function ensureMariadbDatabaseAndUser(Site $site, Environment $env): void
    {
        if (! $site->usesMariadb()) {
            return;
        }
        if (! $env->db_name) {
            $env->db_name = 'drupal_' . preg_replace('/[^a-z0-9_]/', '_', $env->slug);
        }
        if (! $env->db_user) {
            $env->db_user = 'drupal_' . substr(preg_replace('/[^a-z0-9_]/', '_', $env->slug), 0, 14);
        }
        if (! $env->getDbPasswordDecrypted()) {
            $env->db_password = bin2hex(random_bytes(20));
        }
        $env->save();

        $sidecar = 'lifna-' . $site->slug . '-db';
        $rootPwd = $site->getDbRootPasswordDecrypted();
        $envPwd = $env->getDbPasswordDecrypted();
        $sql = sprintf(
            'CREATE DATABASE IF NOT EXISTS `%s` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci; '
            . "CREATE USER IF NOT EXISTS '%s'@'%%' IDENTIFIED BY '%s'; "
            . "ALTER USER '%s'@'%%' IDENTIFIED BY '%s'; "
            . "GRANT ALL ON `%s`.* TO '%s'@'%%'; "
            . 'FLUSH PRIVILEGES;',
            $env->db_name,
            $env->db_user, $envPwd,
            $env->db_user, $envPwd,
            $env->db_name, $env->db_user,
        );
        $process = new Process([
            LocalDocker::binary(), 'exec', '-i', $sidecar,
            'mariadb', '-uroot', "-p{$rootPwd}",
        ]);
        $process->setTimeout(30);
        $process->setInput($sql);
        try {
            $process->run();
        } catch (\Throwable $e) {
            Log::warning('MariaDB DB+user creation failed', ['env' => $env->slug, 'error' => $e->getMessage()]);
        }
    }

    /** Removing the container leaves the env's database on the shared sidecar volume; drop it so the disk is actually freed. */
    private function dropMariadbDatabaseAndUser(Environment $env): void
    {
        $site = $env->site;
        if (! $site instanceof Site || ! $site->usesMariadb() || ! $env->db_name) {
            return;
        }
        $others = Environment::query()->where('site_id', $site->id)->whereKeyNot($env->id);
        // db_user is truncated from the slug, so two envs can share one; never drop what a live env still uses.
        if ((clone $others)->where('db_name', $env->db_name)->exists()) {
            return;
        }
        $sql = sprintf('DROP DATABASE IF EXISTS `%s`; ', str_replace('`', '', $env->db_name));
        if ($env->db_user && ! (clone $others)->where('db_user', $env->db_user)->exists()) {
            $sql .= sprintf("DROP USER IF EXISTS '%s'@'%%'; ", str_replace("'", '', $env->db_user));
        }
        $process = new Process([
            LocalDocker::binary(), 'exec', '-i', 'lifna-' . $site->slug . '-db',
            'mariadb', '-uroot', '-p' . $site->getDbRootPasswordDecrypted(),
        ]);
        $process->setTimeout(60);
        $process->setInput($sql . 'FLUSH PRIVILEGES;');
        try {
            $process->run();
            if (! $process->isSuccessful()) {
                Log::warning('MariaDB DB+user drop failed', ['env' => $env->slug, 'error' => $process->getErrorOutput()]);
            }
        } catch (\Throwable $e) {
            Log::warning('MariaDB DB+user drop failed', ['env' => $env->slug, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Write the generated `lifna.settings.php` into the env's container, then bounce
     * the OPcache so Drupal sees the new config. The runner image's settings.php
     * is expected to `include __DIR__ . '/lifna.settings.php';` at the very end.
     */
    private function writeLifnaSettings(Environment $env, string $docroot = '/var/www/html/web'): void
    {
        $contents = app(SiteSettingsGenerator::class)->generate($env);
        if (trim($contents) === '<?php') {
            return;
        }
        $container = $this->containerName($env->site, $env);

        $process = new Process([
            LocalDocker::binary(), 'exec', '-i', '-u', 'www-data', $container,
            'tee', "{$docroot}/sites/default/lifna.settings.php",
        ]);
        $process->setTimeout(15);
        $process->setInput($contents);
        try {
            $process->run();
        } catch (\Throwable $e) {
            Log::warning('Failed to write lifna.settings.php', ['env' => $env->slug, 'error' => $e->getMessage()]);
        }

        // Matches the config_sync_directory default in lifna.settings.php, so
        // running containers built before the runner created it still install.
        $this->runProcess([
            LocalDocker::binary(), 'exec', '-u', 'www-data', $container,
            'mkdir', '-p', "{$docroot}/../config/sync",
        ], timeout: 15);
    }

    public function deleteEnvironment(Environment $env): bool
    {
        $site = $env->site;
        $container = $this->containerName($site, $env);
        $volume = $this->volumeName($site, $env);

        Log::info("[REAL] Deleting environment {$container}");

        $env->update([
            'status' => 'deleting',
            'server_path' => null,
            'drupal_docroot' => null,
            'health_ok' => false,
        ]);

        $this->removeWorkers($env);
        $this->dockerRm($container);
        $this->dockerRm($this->legacySolrContainerName($site, $env));
        $this->removeMeilisearchSidecar($env);
        $this->removeRabbitmqSidecar($env);
        $this->runProcess([LocalDocker::binary(), 'volume', 'rm', '-f', $volume], timeout: 30);
        $this->runProcess([LocalDocker::binary(), 'volume', 'rm', '-f', app(TenantGitMirror::class)->volumeFor($volume)], timeout: 30);
        $this->dropMariadbDatabaseAndUser($env);

        // Drop the route from the Traefik file provider.
        app(TraefikRouter::class)->regenerate();

        return true;
    }

    public function deleteSite(Site $site): bool
    {
        Log::info("[REAL] Deleting site {$site->slug}");

        $site->update(['status' => 'deleting']);

        foreach ($site->environments()->withTrashed()->get() as $env) {
            $this->deleteEnvironment($env);
        }

        foreach ($site->environments()->withTrashed()->get() as $env) {
            $this->dockerRm($this->legacySolrContainerName($site, $env));
        }

        foreach (['redis', 'db'] as $role) {
            $this->dockerRm('lifna-' . $site->slug . '-' . $role);
        }
        $this->dockerRm('lifna-' . $site->slug . '-solr');
        $this->runProcess([LocalDocker::binary(), 'volume', 'rm', '-f', $this->mariadbVolumeName($site)], timeout: 30);
        $this->runProcess([LocalDocker::binary(), 'volume', 'rm', '-f', 'lifna-' . $site->slug . '-db-data'], timeout: 30);
        $this->runProcess([LocalDocker::binary(), 'network', 'disconnect', '-f', $this->siteNetworkFor($site), self::ROUTER_CONTAINER], timeout: 15);
        $this->runProcess([LocalDocker::binary(), 'network', 'rm', $this->siteNetworkFor($site)], timeout: 15);
        unset($this->isolatedSites[$site->id]);
        app(TraefikRouter::class)->regenerate();

        return true;
    }

    public function runDrushCommand(Environment $env, string $command): array
    {
        $container = $this->containerName($env->site, $env);
        // vendor/bin/drush is a shell wrapper — call it directly, not through `php`.
        $args = [
            LocalDocker::binary(), 'exec', '-u', 'www-data', '-w', '/var/www/html',
            $container, 'sh', '-lc', 'vendor/bin/drush ' . $command,
        ];

        return $this->runProcess($args, timeout: 300);
    }

    public function runComposerInstall(Environment $env): array
    {
        $container = $this->containerName($env->site, $env);
        $args = [
            LocalDocker::binary(), 'exec',
            '-u', 'www-data',
            '-w', '/var/www/html',
            '-e', 'COMPOSER_ALLOW_SUPERUSER=1',
            $container,
            'sh', '-lc', 'rm -rf vendor && composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader',
        ];

        return $this->runProcess($args, timeout: 600);
    }

    public function runtimePhpVersion(Environment $env): ?string
    {
        $result = $this->runProcess([
            LocalDocker::binary(), 'exec',
            '-u', 'www-data',
            $this->containerNameFor($env),
            'php', '-r', 'echo PHP_VERSION;',
        ]);

        return $result['success'] ? trim((string) $result['output']) : null;
    }

    public function prepareRuntimeConfig(Environment $env): array
    {
        $this->restoreManagedRuntimeSettings($env);

        if ($this->mariadbDrupalInstallLooksComplete($env) || $this->hasSuccessfulDdevDatabasePush($env)) {
            $this->clearInstallPendingMarker($env);
        }

        return $this->runProcess([
            LocalDocker::binary(), 'exec',
            $this->containerName($env->site, $env),
            '/usr/local/bin/lifna-heal', '--force',
        ], timeout: 180);
    }

    /**
     * @return array{success: bool, output: string, exit_code: int}
     */
    public function repairRuntimeConfig(Environment $env): array
    {
        $refresh = $this->refreshInstallerScripts($env);
        if (! $refresh['success']) {
            return $refresh;
        }
        $result = $this->prepareRuntimeConfig($env);
        if (! ($result['success'] ?? false)) {
            return ['success' => false, 'output' => (string) ($result['output'] ?? ''), 'exit_code' => (int) ($result['exit_code'] ?? 1)];
        }
        $retire = $this->runProcess([
            LocalDocker::binary(), 'exec', $this->containerNameFor($env),
            'python3', '-c', File::get(base_path('docker/drupal-runner/retire-heal-loop.py')),
        ]);

        return [
            'success' => $retire['success'],
            'output' => $refresh['output'] . "\n" . $result['output'] . "\n" . $retire['output'],
            'exit_code' => $retire['exit_code'],
        ];
    }

    /** @return array{success: bool, output: string, exit_code: int} */
    private function refreshInstallerScripts(Environment $env): array
    {
        $container = $this->containerNameFor($env);
        foreach (['lifna-heal.sh' => 'lifna-heal', 'entrypoint.sh' => 'lifna-entrypoint'] as $source => $target) {
            $temporary = '/usr/local/bin/.' . $target . '-' . Str::random(12);
            $copy = $this->runProcess([
                LocalDocker::binary(), 'cp', base_path('docker/drupal-runner/' . $source), $container . ':' . $temporary,
            ]);
            if (! $copy['success']) {
                return $copy;
            }
            // Atomic replacement leaves any currently executing shell script intact.
            $install = $this->runProcess([
                LocalDocker::binary(), 'exec', $container, 'sh', '-c',
                'chmod 0755 "$1" && chown root:root "$1" && mv -f "$1" "$2"',
                'sh', $temporary, '/usr/local/bin/' . $target,
            ]);
            if (! $install['success']) {
                return $install;
            }
        }

        return [
            'success' => true,
            'output' => 'Updated installer scripts in the existing container.',
            'exit_code' => 0,
        ];
    }

    /**
     * @return array{success: bool, output: string, exit_code: int}
     */
    public function runBuildCommand(Environment $env, string $command): array
    {
        $container = $this->containerNameFor($env);

        return $this->runProcess([
            LocalDocker::binary(), 'exec',
            '-u', 'www-data',
            '-w', '/var/www/html',
            '-e', 'HOME=/tmp',
            '-e', 'NPM_CONFIG_CACHE=/tmp/.npm',
            $container,
            'sh', '-lc', $command,
        ], timeout: 900);
    }

    /**
     * @return array{success: bool, output: string, exit_code: int}
     */
    public function runDeployCommand(Environment $env, string $command): array
    {
        return $this->runProcess([
            LocalDocker::binary(), 'exec',
            '-u', 'www-data',
            '-w', '/var/www/html',
            '-e', 'HOME=/tmp',
            $this->containerNameFor($env),
            'sh', '-lc', $command,
        ], timeout: 900);
    }

    public function runUsageCommand(Environment $env, array $argv): array
    {
        try {
            $binary = LocalDocker::binary();
        } catch (\Throwable $e) {
            return ['success' => false, 'output' => $e->getMessage(), 'exit_code' => 1];
        }

        return $this->runProcess([
            $binary, 'exec', '-u', 'www-data', '-w', '/var/www/html', $this->containerNameFor($env), ...$argv,
        ], timeout: 60, stdoutOnlyOnSuccess: true);
    }

    /** @return array{success: bool, output: string, exit_code: int} */
    public function syncWorkers(Environment $env, bool $restart = false): array
    {
        $site = $env->site;
        if (! $site instanceof Site) {
            return ['success' => false, 'output' => 'The environment has no site.', 'exit_code' => 1];
        }
        $existing = $this->workerContainers($env);
        $spec = $this->runtimeSpec($site, $env);
        $desired = [];
        if ($env->status !== 'paused') {
            foreach ($env->workers()->where('enabled', true)->where('type', '!=', 'schedule')->get() as $worker) {
                $hash = $this->workerHash($worker, $spec);
                for ($n = 1; $n <= $worker->processes; $n++) {
                    $desired["{$spec['container']}-worker-{$worker->id}-{$n}"] = [$worker, $n, $hash];
                }
            }
        }

        $log = [];
        $ok = true;
        foreach ($existing as $name => $current) {
            $keep = isset($desired[$name]) && ! $restart && $current['hash'] === $desired[$name][2] && $current['state'] === 'running';
            if ($keep) {
                unset($desired[$name]);

                continue;
            }
            $this->dockerRm($name);
            if (! isset($desired[$name])) {
                $log[] = "Removed {$name}";
            }
        }

        foreach ($desired as $name => [$worker, $n, $hash]) {
            $result = $this->runProcess($this->workerRunArgs($site, $env, $spec, $worker, $n, $hash), timeout: 60);
            $ok = $ok && $result['success'];
            $log[] = $result['success'] ? "Started {$name}" : "Could not start {$name}: " . trim($result['output']);
        }

        return ['success' => $ok, 'output' => implode("\n", $log) ?: 'Workers are up to date.', 'exit_code' => $ok ? 0 : 1];
    }

    /** @return array{success: bool, output: string, exit_code: int} */
    public function removeWorkers(Environment $env): array
    {
        $names = array_keys($this->workerContainers($env));
        foreach ($names as $name) {
            $this->dockerRm($name);
        }

        return ['success' => true, 'output' => $names === [] ? 'No workers to remove.' : 'Removed ' . implode(', ', $names), 'exit_code' => 0];
    }

    /** @return array<int, array<int, string>> */
    public function workerStatuses(Environment $env): array
    {
        $statuses = [];
        foreach ($this->workerContainers($env) as $current) {
            $statuses[$current['worker']][$current['process']] = $current['state'];
        }

        return $statuses;
    }

    public function supportsWorkers(Environment $env): bool
    {
        return true;
    }

    public function workerLogs(Environment $env, EnvironmentWorker $worker, int $lines = 200): array
    {
        $containers = array_filter($this->workerContainers($env), fn (array $container): bool => $container['worker'] === $worker->id);
        if ($containers === []) {
            return ['success' => true, 'output' => ''];
        }
        ksort($containers);
        $output = [];
        foreach ($containers as $name => $container) {
            $result = $this->runProcess([LocalDocker::binary(), 'logs', '--tail', (string) max(1, min($lines, 2000)), $name], timeout: 15);
            if (count($containers) > 1) {
                $output[] = "== Process {$container['process']} ==";
            }
            $output[] = trim($result['output']);
        }

        return ['success' => true, 'output' => implode("\n", $output)];
    }

    /** @return array<string, array{hash: string, state: string, worker: int, process: int}> */
    private function workerContainers(Environment $env): array
    {
        $result = $this->runProcess([
            LocalDocker::binary(), 'ps', '-a',
            '--filter', "label=lifna.worker_environment_id={$env->id}",
            '--format', '{{.Names}}\t{{.Label "lifna.worker_hash"}}\t{{.State}}\t{{.Label "lifna.worker_id"}}\t{{.Label "lifna.worker_process"}}',
        ], timeout: 15, stdoutOnlyOnSuccess: true);
        if (! $result['success']) {
            return [];
        }

        $containers = [];
        foreach (preg_split('/\R/', trim($result['output'])) ?: [] as $line) {
            $parts = explode("\t", $line);
            if (count($parts) === 5 && $parts[0] !== '') {
                $containers[$parts[0]] = ['hash' => $parts[1], 'state' => $parts[2], 'worker' => (int) $parts[3], 'process' => (int) $parts[4]];
            }
        }

        return $containers;
    }

    /** @param  array{container: string, volume: string, image: string, env: array<string, string>}  $spec */
    private function workerHash(EnvironmentWorker $worker, array $spec): string
    {
        return substr(hash('sha256', (string) json_encode([$worker->commandLine(), $worker->sleep, $spec['image'], $spec['volume'], $spec['env']])), 0, 16);
    }

    /**
     * Same image, volume and variables as the environment's web container, but no Traefik
     * route. Docker's restart policy supervises the loop; the loop reruns the command after it
     * exits, since drush queue:run and most Drupal commands finish rather than run forever.
     *
     * @param  array{container: string, volume: string, image: string, env: array<string, string>}  $spec
     * @return list<mixed>
     */
    private function workerRunArgs(Site $site, Environment $env, array $spec, EnvironmentWorker $worker, int $process, string $hash): array
    {
        $args = [
            LocalDocker::binary(), 'run', '-d', '--init',
            '--name', "{$spec['container']}-worker-{$worker->id}-{$process}",
            '--restart', 'unless-stopped',
            '--network', $this->siteNetwork($site),
            ...$this->environmentLimitArgs(),
            '--user', 'www-data',
            '-w', '/var/www/html',
            '-v', "{$spec['volume']}:/var/www/html",
            '--label', "lifna.site={$site->slug}",
            '--label', "lifna.environment={$env->slug}",
            '--label', "lifna.worker_environment_id={$env->id}",
            '--label', "lifna.worker_id={$worker->id}",
            '--label', "lifna.worker_process={$process}",
            '--label', "lifna.worker_hash={$hash}",
            '-e', 'HOME=/tmp',
            '-e', 'LIFNA_WORKER_COMMAND=' . $worker->commandLine(),
            '-e', 'LIFNA_WORKER_SLEEP=' . $worker->sleep,
        ];
        foreach ($spec['env'] as $key => $value) {
            $args[] = '-e';
            $args[] = "{$key}={$value}";
        }
        $args[] = '--entrypoint';
        $args[] = 'bash';
        $args[] = $spec['image'];
        $args[] = '-c';
        $args[] = self::WORKER_LOOP;

        return $args;
    }

    // The command arrives as a variable, never interpolated into this script, and runs in the
    // background so a stop signal reaches it straight away instead of after it finishes.
    private const string WORKER_LOOP = <<<'SH'
        trap 'kill -TERM "$child" 2>/dev/null; wait "$child"; exit 0' TERM INT
        export PATH="/var/www/html/vendor/bin:$PATH"
        while true; do
            bash -c "$LIFNA_WORKER_COMMAND" & child=$!
            wait "$child"
            sleep "$LIFNA_WORKER_SLEEP" & child=$!
            wait "$child"
        done
        SH;

    public function runComposerUpdate(Environment $env, array $packages): array
    {
        $packages = array_values(array_filter(array_unique($packages)));
        if ($packages === []) {
            return ['success' => false, 'output' => 'No Composer packages selected for update.', 'exit_code' => 1];
        }

        $container = $this->containerName($env->site, $env);
        $args = [
            LocalDocker::binary(), 'exec',
            '-u', 'www-data',
            '-w', '/var/www/html',
            '-e', 'COMPOSER_ALLOW_SUPERUSER=1',
            // Composer 2.9+ refuses to load locked packages with advisories (e.g. an
            // outdated drupal/core), which makes any targeted security update unresolvable.
            '-e', 'COMPOSER_NO_SECURITY_BLOCKING=1',
            $container,
            'composer', 'update',
            ...$packages,
            '--with-all-dependencies',
            '--no-interaction',
            '--prefer-dist',
            '--optimize-autoloader',
        ];

        return $this->runProcess($args, timeout: 1800);
    }

    public function collectDependencyInventory(Environment $env): array
    {
        $process = new Process([
            LocalDocker::binary(), 'exec',
            '-u', 'www-data',
            '-w', '/var/www/html',
            '-e', 'HOME=/tmp',
            $this->containerNameFor($env),
            'php', '-r', $this->dependencyInventoryScript(),
        ]);
        $process->setTimeout(120);

        try {
            $process->run();
        } catch (\Throwable $e) {
            return ['success' => false, 'output' => '', 'exit_code' => 1, 'error_output' => $this->sanitiseLogOutput($e->getMessage())];
        }

        // Unredacted for the same reason as the Composer audit: redaction would corrupt the JSON.
        return [
            'success' => $process->isSuccessful(),
            'output' => $process->getOutput(),
            'exit_code' => $process->getExitCode() ?? 1,
            'error_output' => $this->sanitiseLogOutput($process->getErrorOutput()),
        ];
    }

    public function runComposerAudit(Environment $env): array
    {
        $process = new Process([
            LocalDocker::binary(), 'exec',
            '-u', 'www-data',
            '-w', '/var/www/html',
            '-e', 'HOME=/tmp',
            $this->containerNameFor($env),
            'composer', 'audit', '--format=json', '--no-interaction',
        ]);
        $process->setTimeout(300);

        try {
            $process->run();
        } catch (\Throwable $e) {
            return ['success' => false, 'output' => '', 'exit_code' => 1, 'error_output' => $this->sanitiseLogOutput($e->getMessage())];
        }

        // Composer exits 1/2/3 when it finds vulnerable or abandoned packages, and
        // writes warnings to stderr. Neither may reach the JSON on stdout, and the
        // log redactor must not run over it: advisory titles mention "password" and
        // "token", which the redaction patterns would mangle into invalid JSON.
        $exitCode = $process->getExitCode() ?? 1;

        return [
            'success' => in_array($exitCode, [0, 1, 2, 3], true),
            'output' => $process->getOutput(),
            'exit_code' => $exitCode,
            'error_output' => $this->sanitiseLogOutput($process->getErrorOutput()),
        ];
    }

    /**
     * @param  array<string, string>  $packageVersions
     * @return array{success: bool, output: string, exit_code: int}
     */
    public function updateComposerConstraints(Environment $env, array $packageVersions): array
    {
        $constraints = [];
        foreach ($packageVersions as $package => $version) {
            if ($package === '') {
                continue;
            }
            if ($version === '') {
                continue;
            }

            $constraints[] = "{$package}:{$version}";
        }

        if ($constraints === []) {
            return ['success' => true, 'output' => 'No Composer constraints needed updates.', 'exit_code' => 0];
        }

        $site = $env->site;
        if (! $site instanceof Site) {
            return ['success' => false, 'output' => 'Environment has no site.', 'exit_code' => 1];
        }

        $container = $this->containerName($site, $env);
        $args = [
            LocalDocker::binary(), 'exec',
            '-u', 'www-data',
            '-w', '/var/www/html',
            '-e', 'COMPOSER_ALLOW_SUPERUSER=1',
            $container,
            'composer', 'require',
            ...$constraints,
            '--no-update',
            '--no-interaction',
        ];

        return $this->runProcess($args, timeout: 180);
    }

    public function availableDrupalUpdates(Site $site, string $policy): array
    {
        $env = $site->productionEnvironment ?? $site->environments()->whereNotNull('server_path')->first();
        if (! $env || blank($env->server_path)) {
            return [];
        }

        $container = $this->containerName($site, $env);
        $outdated = $this->runProcess([
            LocalDocker::binary(), 'exec', '-u', 'www-data', '-w', '/var/www/html',
            $container, 'composer', 'outdated', 'drupal/*', '--format=json',
        ], timeout: 180);

        if (! $outdated['success'] && ! str_contains((string) $outdated['output'], '"installed"')) {
            Log::warning('[REAL] Composer outdated failed', ['site' => $site->slug, 'output' => $outdated['output']]);

            return [];
        }

        $payload = $this->decodeComposerJson($outdated['output']);
        $installed = $payload['installed'] ?? [];
        if (! is_array($installed)) {
            return [];
        }

        $securityPackages = array_values(array_unique(array_merge(
            $this->composerAuditPackages($container),
            $this->drupalSecurityUpdatePackages($container),
            $this->drupalUpdateStatusSecurityPackages($container),
        )));

        $updates = [];
        foreach ($installed as $package) {
            if (! is_array($package)) {
                continue;
            }

            $name = (string) ($package['name'] ?? '');
            $current = is_scalar($package['version'] ?? null) ? (string) $package['version'] : null;
            $latest = is_scalar($package['latest'] ?? null) ? (string) $package['latest'] : null;
            $latestStatus = is_scalar($package['latest-status'] ?? null) ? (string) $package['latest-status'] : null;
            if (! str_starts_with($name, 'drupal/')) {
                continue;
            }
            if (! $current) {
                continue;
            }
            if (! $latest) {
                continue;
            }
            if ($current === $latest) {
                continue;
            }

            $isSecurityUpdate = in_array($name, $securityPackages, true);
            if ($policy === 'security' && ! $isSecurityUpdate) {
                continue;
            }

            if (! $isSecurityUpdate && $policy !== 'major' && $latestStatus === 'update-possible') {
                continue;
            }

            $updates[] = [
                'package_name' => $name,
                'current_version' => $current,
                'new_version' => $latest,
                'package_type' => str_starts_with($name, 'drupal/core') ? 'core' : 'module',
                'is_security_update' => $isSecurityUpdate,
                'advisory_url' => $isSecurityUpdate ? 'https://www.drupal.org/security' : null,
                'selected' => true,
            ];
        }

        return $updates;
    }

    public function runHealthCheck(Environment $env): array
    {
        $container = $this->containerName($env->site, $env);

        // Use -L (follow redirects) and accept any 2xx/3xx as a sign the web server is responding.
        // A fresh Drupal CMS site returns 302 to the installer until install completes — that's healthy.
        $http = $this->runProcess([
            LocalDocker::binary(), 'exec', $container,
            'curl', '-sS', '-o', '/dev/null', '-w', '%{http_code}', 'http://localhost/',
        ], timeout: 15);

        $httpStatus = (int) trim((string) $http['output']);
        $httpOk = $httpStatus >= 200 && $httpStatus < 400;

        // drush bootstrap is informational — fails until Drupal is installed
        $drush = $this->runDrushCommand($env, 'status --field=bootstrap');
        $drushOk = $drush['success'] && stripos((string) $drush['output'], 'Successful') !== false;

        if ($drushOk && $this->drupalInstallLooksComplete($env)) {
            $this->clearInstallPendingMarker($env);
        }

        $message = $httpOk
            ? ($drushOk
                ? "Health checks passed (HTTP {$httpStatus}, Drupal bootstrap ok)."
                : "Web server responding (HTTP {$httpStatus}). Drupal not yet installed — complete the installer in your browser.")
            : "Health check failed (HTTP {$httpStatus}).";

        return [
            'success' => $httpOk,
            'http_status' => $httpStatus,
            'drush_status' => $drushOk,
            'message' => $message,
        ];
    }

    public function browserInstallPending(Environment $env): bool
    {
        if (blank($env->server_path)) {
            return false;
        }

        $check = $this->runProcess([
            LocalDocker::binary(), 'exec', $this->containerNameFor($env), 'test', '-f', '/var/www/html/.lifna-install-pending',
        ], timeout: 5);

        if (! $check['success']) {
            return false;
        }

        $drush = $this->runDrushCommand($env, 'status --field=bootstrap');
        $drushOk = $drush['success'] && stripos((string) $drush['output'], 'Successful') !== false;
        // Drush bootstraps as soon as the installer has created the system
        // tables, long before it finishes. Treating that as installed let
        // scheduled cron run against a half-installed site mid-batch.
        if ($drushOk && $this->drupalInstallLooksComplete($env)) {
            $this->clearInstallPendingMarker($env);

            return false;
        }

        return true;
    }

    // Drupal creates uid 1 as "placeholder-for-uid-1" at the start of every
    // install and only renames it when the admin account is configured.
    private function drupalInstallLooksComplete(Environment $env): bool
    {
        if ($env->site instanceof Site && $env->site->usesMariadb()) {
            return $this->mariadbDrupalInstallLooksComplete($env);
        }

        $check = $this->runDrushCommand($env, 'php:eval ' . escapeshellarg(
            '$a = \\Drupal::entityTypeManager()->getStorage("user")->load(1); echo ($a && $a->getAccountName() !== "placeholder-for-uid-1") ? 1 : 0;',
        ));

        return $check['success'] && str_ends_with(trim((string) $check['output']), '1');
    }

    public function fetchGitLog(Site $site, string $branch): array
    {
        $env = $site->productionEnvironment ?? $site->environments()->first();
        if (! $env) {
            return [];
        }

        $result = $this->gitExec($env, ['log', '--max-count=20', '--pretty=format:%H%x09%s%x09%an%x09%aI', $branch]);
        if (! $result['success']) {
            return [];
        }

        $entries = [];
        foreach (preg_split('/\r?\n/', trim((string) $result['output'])) as $line) {
            $parts = explode("\t", $line);
            if (count($parts) < 4) {
                continue;
            }
            $entries[] = [
                'hash' => substr($parts[0], 0, 8),
                'message' => $parts[1],
                'author' => $parts[2],
                'date' => $parts[3],
            ];
        }

        return $entries;
    }

    public function createBranch(Site $site, string $branch, string $from = 'main'): bool
    {
        $env = $site->productionEnvironment ?? $site->environments()->first();
        if (! $env) {
            return false;
        }

        $fetch = $this->gitExec($env, ['fetch', 'origin']);
        $branchCmd = $this->gitExec($env, ['branch', $branch, "origin/{$from}"]);
        // Best-effort push; on read-only tokens this just no-ops.
        $this->gitExec($env, ['push', '--set-upstream', 'origin', $branch]);

        return $fetch['success'] && ($branchCmd['success'] || str_contains((string) $branchCmd['output'], 'already exists'));
    }

    public function mergeBranch(Site $site, string $from, string $into): bool
    {
        $env = $site->productionEnvironment ?? $site->environments()->first();
        if (! $env) {
            return false;
        }

        $this->gitExec($env, ['fetch', 'origin']);
        $this->gitExec($env, ['checkout', $into]);
        $merge = $this->gitExec($env, ['merge', '--no-edit', "origin/{$from}"]);
        if (! $merge['success']) {
            return false;
        }

        // Push the merge back to origin. If this fails (read-only token,
        // network blip, branch protection rule blocking direct pushes…) we
        // MUST NOT report success, because DeploymentService's first step
        // is `git fetch && git reset --hard origin/{branch}` — which would
        // silently overwrite our local merge with the unmerged upstream
        // and ship stale prod code. Reset the local branch back to origin
        // so the working tree doesn't drift, and surface the failure.
        $push = $this->gitExec($env, ['push', 'origin', $into]);
        if (! $push['success']) {
            $this->gitExec($env, ['reset', '--hard', "origin/{$into}"]);

            return false;
        }

        return true;
    }

    /**
     * Run a `git` command inside the environment container as the www-data user.
     * Public so DeploymentService can fetch+reset before composer install.
     */
    public function runGitCommand(Environment $env, array $args): array
    {
        $isHardReset = ($args[0] ?? null) === 'reset' && in_array('--hard', $args, true);
        $isComposerLockBlobRead = ($args[0] ?? null) === 'show'
            && isset($args[1])
            && str_ends_with((string) $args[1], ':composer.lock');

        if ($isHardReset) {
            $this->prepareForGitHardReset($env);
        }

        $result = $this->gitExec($env, $args, stdoutOnlyOnSuccess: $isComposerLockBlobRead);

        if ($isHardReset && $result['success']) {
            $this->restoreManagedRuntimeSettings($env);
        }

        return $result;
    }

    public function scrubGitCredentials(Environment $env, bool $recreate = false): array
    {
        $site = $env->site;
        if (! $site instanceof Site || blank($site->git_remote_url)) {
            return ['success' => true, 'token_in_container_env' => false, 'recreated' => false, 'output' => 'No git remote.'];
        }

        $container = $this->containerName($site, $env);
        $docker = LocalDocker::binary();

        $reset = $this->runProcess([
            $docker, 'exec', '-u', 'www-data', $container, 'sh', '-c',
            'cd /var/www/html && git remote set-url origin ' . escapeshellarg(TenantGitMirror::remoteUrl($site))
                . ' && rm -f .git/FETCH_HEAD',
        ], timeout: 30);

        // The token was passed with `docker run -e`, so it stays in the container
        // config (and every process's environment) until the container is recreated.
        $inspect = $this->runProcess([
            $docker, 'inspect', '--format', '{{range .Config.Env}}{{println .}}{{end}}', $container,
        ], timeout: 15);
        $tokenInEnv = $inspect['success'] && preg_match('/^LIFNA_GIT_TOKEN=/mi', (string) $inspect['output']) === 1;

        $recreated = false;
        if ($tokenInEnv && $recreate) {
            $recreated = $this->createEnvironment($site, $env);
            $tokenInEnv = ! $recreated;
        }

        return [
            'success' => $reset['success'] && (! $recreate || ! $tokenInEnv),
            'token_in_container_env' => $tokenInEnv,
            'recreated' => $recreated,
            'output' => trim((string) $reset['output']),
        ];
    }

    public function connectRepository(Environment $env): array
    {
        $site = $env->site;
        if (! $site instanceof Site) {
            return ['success' => false, 'output' => "Environment {$env->id} has no site.", 'branches' => []];
        }

        $result = app(TenantGitMirror::class)->attach(
            $env,
            $this->volumeName($site, $env),
            $this->runnerImageFor($env),
            (string) ($env->branch ?: $site->git_default_branch),
        );

        return [
            'success' => $result['success'],
            'output' => $this->sanitiseLogOutput($result['output']),
            'branches' => $result['branches'],
        ];
    }

    public function finishRepositoryConnection(Environment $env, bool $rollBack): array
    {
        $site = $env->site;
        if (! $site instanceof Site) {
            return ['success' => false, 'output' => "Environment {$env->id} has no site."];
        }
        $result = app(TenantGitMirror::class)->finish($env, $this->volumeName($site, $env), $this->runnerImageFor($env), $rollBack);

        return ['success' => $result['success'], 'output' => $this->sanitiseLogOutput($result['output'])];
    }

    public function refreshRunnerContainer(Environment $env, bool $recreate = false): array
    {
        $site = $env->site;
        if (! $site instanceof Site) {
            return ['success' => false, 'stale' => false, 'recreated' => false, 'output' => 'Missing site.'];
        }

        $docker = LocalDocker::binary();
        $container = $this->containerName($site, $env);
        $image = $this->runnerImageFor($env);

        $running = $this->runProcess([$docker, 'inspect', '--format', '{{.Image}}', $container], timeout: 15);
        if (! $running['success']) {
            return ['success' => false, 'stale' => false, 'recreated' => false, 'output' => "Could not inspect {$container}: " . trim((string) $running['output'])];
        }

        $current = $this->runProcess([$docker, 'image', 'inspect', '--format', '{{.Id}}', $image], timeout: 15);
        if (! $current['success']) {
            return ['success' => false, 'stale' => false, 'recreated' => false, 'output' => "Could not inspect image {$image}: " . trim((string) $current['output'])];
        }

        if (trim((string) $running['output']) === trim((string) $current['output'])) {
            return ['success' => true, 'stale' => false, 'recreated' => false, 'output' => "{$container} runs the current {$image}."];
        }

        if (! $recreate) {
            return ['success' => true, 'stale' => true, 'recreated' => false, 'output' => "{$container} runs an older {$image}."];
        }

        $recreated = $this->createEnvironment($site, $env);

        return [
            'success' => $recreated,
            'stale' => ! $recreated,
            'recreated' => $recreated,
            'output' => $recreated ? "{$container} recreated on the current {$image}." : ($env->fresh()?->health_message ?: "Failed to recreate {$container}."),
        ];
    }

    public function dumpDatabase(Environment $env, string $outputPath): array
    {
        $site = $env->site;

        // MariaDB tier — mysqldump from inside the per-site sidecar, piped
        // through gzip in the same shell so we don't carry an uncompressed
        // dump in memory or over a docker exec stream. Password set via
        // MYSQL_PWD env (not -p flag) so it doesn't show up in `ps aux`.
        if ($site->usesMariadb() && $env->db_name && $env->db_user) {
            $envPwd = $env->getDbPasswordDecrypted();
            if (! $envPwd) {
                return ['success' => false, 'output' => "No DB password on {$env->slug}", 'exit_code' => 1];
            }
            $sidecar = 'lifna-' . $site->slug . '-db';
            $shellCmd = sprintf(
                <<<'SH'
export MYSQL_PWD=%s
tmp="$(mktemp)"
trap 'rm -f "$tmp"' EXIT
dump_client="$(command -v mariadb-dump || command -v mysqldump || true)"
test -n "$dump_client" || { echo "No MariaDB dump client found" >&2; exit 1; }
"$dump_client" --single-transaction --quick --no-tablespaces --routines --triggers -u%s %s > "$tmp" || exit $?
test -s "$tmp" || { echo "database dump produced an empty file" >&2; exit 1; }
gzip -c "$tmp"
SH,
                escapeshellarg($envPwd),
                escapeshellarg($env->db_user),
                escapeshellarg($env->db_name),
            );

            return $this->streamToFile([
                LocalDocker::binary(), 'exec', $sidecar,
                'sh', '-c', $shellCmd,
            ], $outputPath, timeout: 1200);
        }

        // SQLite tier — copy the .sqlite file directly. Drush's SQL dump
        // references Drupal's NOCASE_UTF8 collation which sqlite3 can't
        // load on import, so a logical dump round-trips poorly.
        $container = $this->containerName($site, $env);
        $dbPath = $this->resolveDatabasePath($env);
        if ($dbPath === '' || $dbPath === '0') {
            return ['success' => false, 'output' => 'Could not resolve SQLite path for ' . $env->slug, 'exit_code' => 1];
        }

        return $this->streamToFile([
            LocalDocker::binary(), 'exec', $container,
            'sh', '-c', 'gzip -c ' . escapeshellarg($dbPath),
        ], $outputPath, timeout: 600);
    }

    public function listBranches(Environment $env): array
    {
        // Fetch remotes first so we have the latest list, then list remote branches
        $this->gitExec($env, ['fetch', '--prune', 'origin']);
        $result = $this->gitExec($env, ['for-each-ref', '--format=%(refname:short)', 'refs/remotes/origin/']);

        if (! $result['success']) {
            return [];
        }

        return $this->parseRemoteBranchRefs($result['output']);
    }

    protected function parseRemoteBranchRefs(string $output): array
    {
        $branches = [];
        foreach (preg_split('/\r?\n/', trim($output)) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if ($line === 'origin') {
                continue;
            }
            if ($line === 'HEAD') {
                continue;
            }
            if (str_ends_with($line, '/HEAD')) {
                continue;
            }

            // Strip the "origin/" prefix
            $branches[] = preg_replace('|^origin/|', '', $line);
        }
        sort($branches);

        return array_values(array_unique($branches));
    }

    public function dumpFiles(Environment $env, string $outputPath): array
    {
        $container = $this->containerName($env->site, $env);
        $docroot = $this->drupalDocrootFor($env);
        $siteDefault = escapeshellarg("{$docroot}/sites/default");

        return $this->streamToFile([
            LocalDocker::binary(), 'exec', $container,
            'sh', '-lc',
            "mkdir -p {$siteDefault}/files && tar -czf - -C {$siteDefault} files",
        ], $outputPath, timeout: 1200);
    }

    public function dumpCodebase(Environment $env, string $outputPath): array
    {
        $container = $this->containerName($env->site, $env);

        return $this->streamToFile([
            LocalDocker::binary(), 'exec', $container,
            'tar', '-czf', '-',
            '--exclude=./db',
            '--exclude=./web/sites/default/files',
            '--exclude=./public_html/sites/default/files',
            '--exclude=./sites/default/files',
            '--exclude=./.git',
            '--exclude=./vendor',
            '--exclude=.env',
            '--exclude=.env.*',
            '--exclude=*.pem',
            '--exclude=*.key',
            '--exclude=id_rsa',
            '--exclude=id_ed25519',
            '--exclude=settings.php',
            '--exclude=settings.local.php',
            '--exclude=lifna.settings.php',
            '-C', '/var/www/html', '.',
        ], $outputPath, timeout: 1800);
    }

    /** @return array{success: bool, output: string, exit_code: int} */
    public function streamExportComponent(Environment $env, string $type, callable $consumer): array
    {
        $site = $env->site;
        $container = $this->containerName($site, $env);
        $input = null;
        if ($type === 'database' && $site->usesMariadb() && $env->db_name && $env->db_user) {
            $password = $env->getDbPasswordDecrypted();
            if (! $password) {
                return ['success' => false, 'output' => 'Database credentials unavailable.', 'exit_code' => 1];
            }
            $command = sprintf('set -o pipefail; IFS= read -r MYSQL_PWD; export MYSQL_PWD; dump_client="$(command -v mariadb-dump || command -v mysqldump || true)"; test -n "$dump_client" || exit 1; "$dump_client" --single-transaction --quick --no-tablespaces --routines --triggers -u%s %s | gzip -c',
                escapeshellarg($env->db_user), escapeshellarg($env->db_name));
            $input = $password . "\n";
            $args = [LocalDocker::binary(), 'exec', '-i', 'lifna-' . $site->slug . '-db', 'bash', '-c', $command];
        } elseif ($type === 'database') {
            $path = $this->resolveDatabasePath($env);
            if ($path === '' || $path === '0') {
                return ['success' => false, 'output' => 'Database unavailable.', 'exit_code' => 1];
            }
            $args = [LocalDocker::binary(), 'exec', $container, 'sh', '-c', 'gzip -c ' . escapeshellarg($path)];
        } elseif ($type === 'files') {
            $dir = escapeshellarg($this->drupalDocrootFor($env) . '/sites/default');
            $args = [LocalDocker::binary(), 'exec', $container, 'sh', '-c', "if [ -d {$dir}/files ]; then tar -czf - -C {$dir} files; else tar -czf - --files-from /dev/null; fi"];
        } elseif ($type === 'code') {
            $args = [LocalDocker::binary(), 'exec', $container, 'tar', '-czf', '-', '--exclude=./db', '--exclude=./web/sites/default/files', '--exclude=./public_html/sites/default/files', '--exclude=./sites/default/files', '--exclude=./.git', '--exclude=./vendor', '--exclude=.env', '--exclude=.env.*', '--exclude=.ssh', '--exclude=.aws', '--exclude=.netrc', '--exclude=.htpasswd', '--exclude=auth.json', '--exclude=private', '--exclude=private_files', '--exclude=*.pem', '--exclude=*.key', '--exclude=*.p12', '--exclude=*.pfx', '--exclude=id_rsa', '--exclude=id_ed25519', '--exclude=settings.php', '--exclude=settings.*.php', '--exclude=lifna.settings.php', '-C', '/var/www/html', '.'];
        } else {
            return ['success' => false, 'output' => 'Unsupported export component.', 'exit_code' => 1];
        }

        $process = new Process($args);
        $process->setTimeout(1800);
        $process->disableOutput();
        if ($input !== null) {
            $process->setInput($input);
        }
        $stderr = '';
        $process->run(function ($type, string $buffer) use ($consumer, &$stderr): void {
            if ($type === Process::OUT) {
                $consumer($buffer);
            } else {
                $stderr .= substr($buffer, 0, max(0, 16384 - strlen($stderr)));
            }
        });

        return ['success' => $process->isSuccessful(), 'output' => $this->sanitiseLogOutput($stderr), 'exit_code' => $process->getExitCode() ?? 1];
    }

    public function restoreDatabase(Environment $env, string $inputPath): array
    {
        $site = $env->site;
        if (! $site instanceof Site) {
            return ['success' => false, 'output' => "Environment {$env->slug} has no site.", 'exit_code' => 1];
        }

        if (! is_file($inputPath)) {
            return ['success' => false, 'output' => "Backup file missing: {$inputPath}", 'exit_code' => 1];
        }

        // MariaDB tier — gunzip the dump and pipe into the mariadb client
        // inside the sidecar. The database is emptied first: a dump only drops the
        // tables it holds, so any others would stay and mix two sites' data.
        if ($site->usesMariadb()) {
            $this->ensureSidecars($site, $env);
            $this->ensureMariadbDatabaseAndUser($site, $env);
            $fresh = $env->fresh(['site']);
            if ($fresh instanceof Environment) {
                $env = $fresh;
                $site = $env->site;
            }

            if (! $site instanceof Site || ! $env->db_name || ! $env->db_user) {
                return ['success' => false, 'output' => "MariaDB credentials are missing on {$env->slug}", 'exit_code' => 1];
            }

            $envPwd = $env->getDbPasswordDecrypted();
            if (! $envPwd) {
                return ['success' => false, 'output' => "No DB password on {$env->slug}", 'exit_code' => 1];
            }
            $sidecar = 'lifna-' . $site->slug . '-db';
            $shellCmd = sprintf(
                <<<'SH'
export MYSQL_PWD=%1$s
tmp="$(mktemp)"
trap 'rm -f "$tmp"' EXIT
gunzip -c > "$tmp" || exit $?
test -s "$tmp" || { echo "database backup is empty after decompression" >&2; exit 1; }
mariadb -u%2$s -e %4$s || exit $?
mariadb -u%2$s %3$s < "$tmp"
SH,
                escapeshellarg($envPwd),
                escapeshellarg($env->db_user),
                escapeshellarg($env->db_name),
                escapeshellarg("DROP DATABASE IF EXISTS `{$env->db_name}`; CREATE DATABASE `{$env->db_name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;"),
            );

            return $this->streamFromFile($inputPath, [
                LocalDocker::binary(), 'exec', '-i', $sidecar,
                'sh', '-c', $shellCmd,
            ], timeout: 1200);
        }

        // SQLite tier — overwrite the .sqlite file with the gunzipped backup.
        $container = $this->containerName($site, $env);
        $dbPath = $this->resolveDatabasePath($env);
        if ($dbPath === '' || $dbPath === '0') {
            return ['success' => false, 'output' => 'Could not resolve SQLite path for ' . $env->slug, 'exit_code' => 1];
        }

        $escaped = escapeshellarg($dbPath);

        return $this->streamFromFile($inputPath, [
            LocalDocker::binary(), 'exec', '-i', $container,
            'sh', '-c', "mkdir -p \$(dirname {$escaped}) && gunzip -c > {$escaped} && chown www-data:www-data {$escaped}",
        ], timeout: 600);
    }

    public function syncCodebase(Environment $source, Environment $target): array
    {
        $sourceContainer = $this->containerName($source->site, $source);
        $targetContainer = $this->containerName($target->site, $target);

        // Stream composer.json + composer.lock from source → target via tar.
        $args = [
            LocalDocker::binary(), 'exec', $sourceContainer,
            'tar', '-cf', '-', '-C', '/var/www/html', 'composer.json', 'composer.lock',
        ];
        $copy = $this->pipeBetweenContainers($args, [
            LocalDocker::binary(), 'exec', '-i', $targetContainer,
            'tar', '-xf', '-', '-C', '/var/www/html',
        ], timeout: 60);
        if (! $copy['success']) {
            return $copy;
        }

        // Re-assert ownership and run composer install in target
        $this->runProcess([
            LocalDocker::binary(), 'exec', $targetContainer,
            'chown', 'www-data:www-data', '/var/www/html/composer.json', '/var/www/html/composer.lock',
        ], timeout: 10);

        return $this->runComposerInstall($target);
    }

    public function activateRelease(Environment $env, string $archivePath): array
    {
        if (! is_file($archivePath)) {
            return ['success' => false, 'output' => "Release archive missing: {$archivePath}", 'exit_code' => 1];
        }

        // Root, because the swap renames directories the web user may not own and
        // re-owns the new code; the archive itself is already signature-checked.
        return $this->streamFromFile($archivePath, [
            LocalDocker::binary(), 'exec', '-i', '-u', 'root', $this->containerNameFor($env),
            'sh', '-c', self::RELEASE_ACTIVATION_SCRIPT, 'sh', '/var/www/html',
        ], timeout: 600);
    }

    /** Pipe one process's stdout to another's stdin (in-PHP, no shell pipe needed). */
    private function pipeBetweenContainers(array $producerArgs, array $consumerArgs, int $timeout): array
    {
        $producer = new Process($producerArgs);
        $producer->setTimeout($timeout);
        $producer->start();

        $consumer = new Process($consumerArgs);
        $consumer->setTimeout($timeout);
        $consumer->setInput($producer);

        try {
            $consumer->run();
        } catch (\Throwable $e) {
            return ['success' => false, 'output' => $this->sanitiseLogOutput($e->getMessage()), 'exit_code' => 1];
        }

        $producer->wait();

        $output = trim($producer->getErrorOutput() . "\n" . $consumer->getErrorOutput() . "\n" . $consumer->getOutput());
        $ok = $producer->isSuccessful() && $consumer->isSuccessful();

        return [
            'success' => $ok,
            'output' => $this->sanitiseLogOutput($output),
            'exit_code' => $consumer->getExitCode() ?? 1,
        ];
    }

    /**
     * Resolve and verify the active SQLite file path inside the environment container.
     * Imported Drupal sites commonly use a different path from Lifna's default.
     *
     * @return array{success: bool, path?: string, output: string, exit_code: int}
     */
    public function resolveSqliteDatabasePath(Environment $env): array
    {
        $container = $this->containerName($env->site, $env);

        // Ask Drupal for the live connection's database path
        $result = $this->runProcess([
            LocalDocker::binary(), 'exec', '-u', 'www-data', '-w', '/var/www/html', $container,
            'vendor/bin/drush', 'php:eval',
            'echo \Drupal\Core\Database\Database::getConnection()->getConnectionOptions()["database"] ?? "";',
        ], timeout: 15);

        $path = trim((string) $result['output']);
        $candidates = [];
        if ($result['success'] && str_starts_with($path, '/var/www/html/')) {
            $candidates[] = $path;
        }

        // A fresh container or a legacy Drupal site may not have Drush available,
        // so include the known Lifna defaults across every supported docroot.
        $candidates = array_unique(array_merge($candidates, [
            '/var/www/html/db/drupal.sqlite',
            '/var/www/html/web/sites/default/files/.ht.sqlite',
            '/var/www/html/public_html/sites/default/files/.ht.sqlite',
            '/var/www/html/sites/default/files/.ht.sqlite',
        ]));

        foreach ($candidates as $candidate) {
            $check = $this->runProcess([
                LocalDocker::binary(), 'exec', $container,
                'test', '-f', $candidate,
            ], timeout: 5);
            if ($check['success']) {
                return [
                    'success' => true,
                    'path' => $candidate,
                    'output' => '',
                    'exit_code' => 0,
                ];
            }
        }

        // Imported sites can use arbitrary SQLite filenames. Accept a fallback
        // only when the volume contains exactly one actual SQLite file; multiple
        // candidates are ambiguous and must not be promoted blindly.
        $scan = $this->runProcess([
            LocalDocker::binary(), 'exec', $container,
            'sh', '-c', <<<'SH'
find /var/www/html -xdev -type f \( -name '*.sqlite' -o -name '*.sqlite3' -o -name '*.db' \) -size +0c -exec sh -c '
    for file do
        if [ "$(head -c 15 "$file" 2>/dev/null)" = "SQLite format 3" ]; then
            printf "%s\n" "$file"
        fi
    done
' sh {} + 2>/dev/null
SH,
        ], timeout: 15);
        $sqliteFiles = array_values(array_unique(array_filter(
            array_map(trim(...), preg_split('/\R/', (string) $scan['output']) ?: []),
            fn (string $candidate): bool => str_starts_with($candidate, '/var/www/html/'),
        )));

        if (count($sqliteFiles) === 1) {
            return [
                'success' => true,
                'path' => $sqliteFiles[0],
                'output' => '',
                'exit_code' => 0,
            ];
        }

        $details = trim((string) $result['output']);
        if (count($sqliteFiles) > 1) {
            $details = 'Multiple SQLite database files were found: ' . implode(', ', $sqliteFiles) . '.';
        }

        return [
            'success' => false,
            'output' => "No SQLite database file was found for {$env->slug}."
                . ($details !== '' ? " Drupal lookup: {$details}" : ''),
            'exit_code' => $result['exit_code'] ?? 1,
        ];
    }

    /**
     * Backups/restores can initialize a fresh environment, where the entrypoint
     * creates Lifna's default SQLite file after this lookup.
     */
    private function resolveDatabasePath(Environment $env): string
    {
        $resolved = $this->resolveSqliteDatabasePath($env);
        if ($resolved['success'] && isset($resolved['path'])) {
            return $resolved['path'];
        }

        $defaultPath = '/var/www/html/db/drupal.sqlite';
        Log::info("[REAL] Defaulting SQLite path to {$defaultPath} for fresh env {$env->slug}");

        return $defaultPath;
    }

    public function restoreFiles(Environment $env, string $inputPath): array
    {
        $container = $this->containerName($env->site, $env);
        if (! is_file($inputPath)) {
            return ['success' => false, 'output' => "Files archive missing: {$inputPath}", 'exit_code' => 1];
        }

        $docroot = $this->drupalDocrootFor($env);
        $escapedDocroot = escapeshellarg($docroot);

        $result = $this->streamFromFile($inputPath, [
            LocalDocker::binary(), 'exec', '-i', '-u', 'www-data', $container,
            'sh', '-lc',
            <<<SH
set -e
docroot={$escapedDocroot}
sites_default="\${docroot}/sites/default"
tmp="\$(mktemp -d)"
trap 'rm -rf "\${tmp}"' EXIT

mkdir -p "\${sites_default}"
tar -xzf - -C "\${tmp}"

source_dir=""
for candidate in \
    "\${tmp}/files" \
    "\${tmp}/web/sites/default/files" \
    "\${tmp}/public_html/sites/default/files" \
    "\${tmp}/sites/default/files" \
    "\${tmp}/var/www/html/web/sites/default/files" \
    "\${tmp}/var/www/html/public_html/sites/default/files" \
    "\${tmp}/var/www/html/sites/default/files"
do
    if [ -d "\${candidate}" ]; then
        source_dir="\${candidate}"
        break
    fi
done

if [ -z "\${source_dir}" ]; then
    echo "Files archive did not contain a Drupal files directory." >&2
    exit 1
fi

rm -rf "\${sites_default}/files"
mv "\${source_dir}" "\${sites_default}/files"
SH,
        ], timeout: 1800);

        if ($result['success']) {
            $fresh = $env->fresh(['site']);
            if ($fresh instanceof Environment) {
                $env = $fresh;
            }
            $docroot = $this->drupalDocrootFor($env);
            $this->writeLifnaSettings($env, $docroot);
            $this->ensureLifnaSettingsInclude($env, $docroot);
            $this->clearCompiledDrupalCaches($env, $docroot);
        }

        return $result;
    }

    private function ensureLifnaSettingsInclude(Environment $env, ?string $docroot = null): void
    {
        $site = $env->site;
        if (! $site instanceof Site) {
            return;
        }

        $container = $this->containerName($site, $env);
        $docroot ??= $this->drupalDocrootFor($env);

        $this->runProcess([
            LocalDocker::binary(), 'exec', '-u', 'www-data', $container,
            'sh', '-lc', self::lifnaSettingsIncludeScript($docroot),
        ], timeout: 15);
    }

    /** Shell that makes settings.php include lifna.settings.php last; Pods run it too. */
    public static function lifnaSettingsIncludeScript(string $docroot): string
    {
        $escapedDocroot = escapeshellarg($docroot);

        return <<<SH
docroot={$escapedDocroot}
sites_default="\${docroot}/sites/default"
settings_file="\${sites_default}/settings.php"

mkdir -p "\${sites_default}"
if [ ! -f "\${settings_file}" ] && [ -f "\${sites_default}/default.settings.php" ]; then
    cp "\${sites_default}/default.settings.php" "\${settings_file}"
    chmod 644 "\${settings_file}"
fi

if [ -f "\${settings_file}" ]; then
    chmod u+w "\${settings_file}" 2>/dev/null || true
    tmp="$(mktemp)"
    awk '
        /^\/\/ LIFNA_SETTINGS_INCLUDE$/ { skip = 1; next }
        skip && /^}$/ { skip = 0; next }
        ! skip { print }
    ' "\${settings_file}" > "\${tmp}"
    mv "\${tmp}" "\${settings_file}"
    cat >> "\${settings_file}" <<'EOF'

// LIFNA_SETTINGS_INCLUDE
if (file_exists(__DIR__ . "/lifna.settings.php")) {
    include __DIR__ . "/lifna.settings.php";
}
EOF
fi
SH;
    }

    private function clearCompiledDrupalCaches(Environment $env, ?string $docroot = null): void
    {
        $site = $env->site;
        if (! $site instanceof Site) {
            return;
        }

        $container = $this->containerName($site, $env);
        $docroot ??= $this->drupalDocrootFor($env);
        $filesPhp = escapeshellarg("{$docroot}/sites/default/files/php");
        $this->runProcess([
            LocalDocker::binary(), 'exec', '-u', 'www-data', $container,
            'sh', '-c', "rm -rf {$filesPhp} /tmp/drupal* 2>/dev/null || true",
        ], timeout: 30);
    }

    public function runSqlOnDrupalDb(Environment $env, string $sql): array
    {
        $container = $this->containerName($env->site, $env);
        $process = new Process([
            LocalDocker::binary(), 'exec', '-i', '-u', 'www-data', '-w', '/var/www/html', $container,
            'vendor/bin/drush', 'sql:cli',
        ]);
        $process->setTimeout(300);
        $process->setInput($sql);

        try {
            $process->run();
        } catch (\Throwable $e) {
            return ['success' => false, 'output' => $this->sanitiseLogOutput($e->getMessage()), 'exit_code' => 1];
        }

        return [
            'success' => $process->isSuccessful(),
            'output' => $this->sanitiseLogOutput($process->getOutput() . $process->getErrorOutput()),
            'exit_code' => $process->getExitCode() ?? 1,
        ];
    }

    /** Pipe a host file to a process's stdin and capture stdout/stderr to log. */
    /** @return array{success: bool, output: string, exit_code: int} */
    private function streamFromFile(string $inputPath, array $args, int $timeout): array
    {
        $fp = fopen($inputPath, 'rb');
        if ($fp === false) {
            return ['success' => false, 'output' => "Cannot open {$inputPath}", 'exit_code' => 1];
        }

        $process = new Process($args);
        $process->setTimeout($timeout);
        $process->setInput($fp);

        try {
            $process->run();
        } catch (\Throwable $e) {
            fclose($fp);

            return ['success' => false, 'output' => $this->sanitiseLogOutput($e->getMessage()), 'exit_code' => 1];
        }
        fclose($fp);

        $output = $process->getOutput() . $process->getErrorOutput();

        return [
            'success' => $process->isSuccessful(),
            'output' => $this->sanitiseLogOutput($output),
            'exit_code' => $process->getExitCode() ?? 1,
        ];
    }

    /**
     * Run a process and stream its stdout into $outputPath. stderr is captured separately.
     */
    private function streamToFile(array $args, string $outputPath, int $timeout): array
    {
        $dir = dirname($outputPath);
        if (! is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        $fp = fopen($outputPath, 'wb');
        if ($fp === false) {
            return ['success' => false, 'output' => "Cannot open {$outputPath} for writing", 'exit_code' => 1];
        }

        $process = new Process($args);
        $process->setTimeout($timeout);

        $stderr = '';
        try {
            $process->run(function ($type, string $buffer) use ($fp, &$stderr): void {
                if ($type === Process::OUT) {
                    fwrite($fp, $buffer);
                } else {
                    $stderr .= $buffer;
                }
            });
        } catch (\Throwable $e) {
            fclose($fp);

            return ['success' => false, 'output' => $this->sanitiseLogOutput($e->getMessage()), 'exit_code' => 1];
        }
        fclose($fp);

        return [
            'success' => $process->isSuccessful(),
            'output' => $this->sanitiseLogOutput($stderr),
            'exit_code' => $process->getExitCode() ?? 1,
        ];
    }

    private function gitExec(Environment $env, array $args, bool $stdoutOnlyOnSuccess = false): array
    {
        $remoteOp = $this->remoteGitOperation($args);
        if ($remoteOp !== null) {
            return $this->runRemoteGitOperation($env, $remoteOp);
        }

        $container = $this->containerName($env->site, $env);
        $cmd = array_merge(
            [LocalDocker::binary(), 'exec', '-u', 'www-data', '-w', '/var/www/html', $container, 'git'],
            $args,
        );

        return $this->runProcess($cmd, timeout: 120, stdoutOnlyOnSuccess: $stdoutOnlyOnSuccess);
    }

    /**
     * Recognises `fetch [--prune] origin [...]` and `push [--set-upstream|-u] origin <src>[:<dst>]`.
     * These are the only git calls that talk to the remote, so they're routed
     * through the mirror instead of running in the tenant container.
     *
     * @param  array<mixed>  $args
     * @return array{command: 'fetch', prune: bool}|array{command: 'push', source: string, destination: string, set_upstream: bool}|array{command: 'unsupported'}|null
     */
    private function remoteGitOperation(array $args): ?array
    {
        $command = $args[0] ?? null;
        if (! in_array($command, ['fetch', 'push'], true)) {
            return null;
        }

        $flags = [];
        $positional = [];
        foreach (array_slice($args, 1) as $arg) {
            if (! is_string($arg)) {
                return ['command' => 'unsupported'];
            }
            if (str_starts_with($arg, '-')) {
                $flags[] = $arg;
            } else {
                $positional[] = $arg;
            }
        }

        if (($positional[0] ?? null) !== 'origin') {
            return null;
        }

        if ($command === 'fetch') {
            return ['command' => 'fetch', 'prune' => in_array('--prune', $flags, true) || in_array('-p', $flags, true)];
        }

        $refspec = $positional[1] ?? null;
        if ($refspec === null || count($positional) > 2) {
            return ['command' => 'unsupported'];
        }
        [$source, $destination] = str_contains($refspec, ':') ? explode(':', $refspec, 2) : [$refspec, $refspec];

        return [
            'command' => 'push',
            'source' => $source,
            'destination' => str_starts_with($destination, 'refs/heads/') ? substr($destination, strlen('refs/heads/')) : $destination,
            'set_upstream' => in_array('--set-upstream', $flags, true) || in_array('-u', $flags, true),
        ];
    }

    /**
     * @param  array{command: 'fetch', prune: bool}|array{command: 'push', source: string, destination: string, set_upstream: bool}|array{command: 'unsupported'}  $op
     * @return array{success: bool, output: string, exit_code: int}
     */
    private function runRemoteGitOperation(Environment $env, array $op): array
    {
        $site = $env->site;
        if (! $site instanceof Site || blank($site->git_remote_url)) {
            return ['success' => false, 'output' => 'This site has no git remote configured.', 'exit_code' => 1];
        }

        $mirror = app(TenantGitMirror::class);
        $volume = $this->volumeName($site, $env);
        $image = $this->runnerImageFor($env);

        $result = match ($op['command']) {
            'fetch' => $mirror->fetch($env, $volume, $image, $op['prune']),
            'push' => $mirror->push($env, $volume, $image, $op['source'], $op['destination'], $op['set_upstream']),
            default => ['success' => false, 'output' => 'Unsupported git remote operation.', 'exit_code' => 1],
        };
        $result['output'] = $this->sanitiseLogOutput($result['output']);

        return $result;
    }

    private function prepareForGitHardReset(Environment $env): void
    {
        $site = $env->site;
        if (! $site instanceof Site) {
            return;
        }

        $container = $this->containerName($site, $env);

        $this->runProcess([
            LocalDocker::binary(), 'exec', $container,
            'sh', '-lc',
            'for sites_default in /var/www/html/web/sites/default /var/www/html/public_html/sites/default /var/www/html/sites/default; do '
                . 'if [ -d "$sites_default" ]; then '
                . 'chmod u+w "$sites_default" 2>/dev/null || true; '
                . 'find "$sites_default" -maxdepth 1 -type f '
                . '\( -name settings.php -o -name services.yml \) '
                . '-exec chmod u+w {} + 2>/dev/null || true; '
                . 'fi; '
                . 'done',
        ], timeout: 15);
    }

    private function restoreManagedRuntimeSettings(Environment $env): void
    {
        $fresh = $env->fresh(['site']);
        if ($fresh instanceof Environment) {
            $env = $fresh;
        }

        $this->prepareForGitHardReset($env);
        $docroot = $this->drupalDocrootFor($env);
        $this->writeLifnaSettings($env, $docroot);
        $this->ensureLifnaSettingsInclude($env, $docroot);
        $this->clearCompiledDrupalCaches($env, $docroot);
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function containerName(Site $site, Environment $env): string
    {
        return 'lifna-' . $site->slug . '-' . $env->slug;
    }

    private function legacySolrContainerName(Site $site, Environment $env): string
    {
        return 'lifna-' . $site->slug . '-' . $env->slug . '-solr';
    }

    public function clearInstallPendingMarker(Environment $env): void
    {
        $this->runProcess([
            LocalDocker::binary(), 'exec', $this->containerNameFor($env), 'rm', '-f', '/var/www/html/.lifna-install-pending',
        ], timeout: 5);
    }

    // Drupal 11.4.14+ ties an install to the browser session that first
    // reached the full bootstrap. Once that session is lost, the half-built
    // database refuses every other browser, so the only way on is a clean one.
    public function restartBrowserInstall(Environment $env): array
    {
        $site = $env->site;
        if (! $site instanceof Site || ! $site->usesMariadb() || ! $env->db_name || ! $env->db_user) {
            return ['success' => false, 'message' => "{$env->name} has no managed database to reset."];
        }

        if (! $this->browserInstallPending($env)) {
            return ['success' => false, 'message' => "Drupal is already installed on {$env->name}, so its database was left alone."];
        }

        $database = str_replace('`', '', $env->db_name);
        $user = str_replace("'", '', $env->db_user);
        $process = new Process([
            LocalDocker::binary(), 'exec', '-i', 'lifna-' . $site->slug . '-db',
            'mariadb', '-uroot', '-p' . $site->getDbRootPasswordDecrypted(),
        ]);
        $process->setTimeout(60);
        $process->setInput(sprintf(
            'DROP DATABASE IF EXISTS `%1$s`; '
            . 'CREATE DATABASE `%1$s` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci; '
            . "GRANT ALL ON `%1\$s`.* TO '%2\$s'@'%%'; "
            . 'FLUSH PRIVILEGES;',
            $database,
            $user,
        ));

        try {
            $process->run();
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => 'Resetting the database failed: ' . $this->sanitiseLogOutput($e->getMessage())];
        }

        if (! $process->isSuccessful()) {
            return ['success' => false, 'message' => 'Resetting the database failed: ' . $this->sanitiseLogOutput(trim($process->getErrorOutput()))];
        }

        return ['success' => true, 'message' => "Emptied the {$env->name} database. Open the installer and run it in one browser tab."];
    }

    private function mariadbDrupalInstallLooksComplete(Environment $env): bool
    {
        $site = $env->site;
        if (! $site instanceof Site || ! $site->usesMariadb() || ! $env->db_name || ! $env->db_user) {
            return false;
        }

        $envPwd = $env->getDbPasswordDecrypted();
        if (! $envPwd) {
            return false;
        }

        $sidecar = 'lifna-' . $site->slug . '-db';
        $shellCmd = sprintf(
            <<<'SH'
export MYSQL_PWD=%s
table_count="$(mariadb -N -B -u%s %s -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('config', 'users_field_data')" 2>/dev/null || printf 0)"
if [ "$table_count" != "2" ]; then
    printf '0'
    exit 0
fi
uid1_name="$(mariadb -N -B -u%s %s -e "SELECT COALESCE(name, '') FROM users_field_data WHERE uid = 1 LIMIT 1" 2>/dev/null || true)"
if [ -n "$uid1_name" ] && [ "$uid1_name" != "placeholder-for-uid-1" ]; then
    printf '1'
else
    printf '0'
fi
SH,
            escapeshellarg($envPwd),
            escapeshellarg($env->db_user),
            escapeshellarg($env->db_name),
            escapeshellarg($env->db_user),
            escapeshellarg($env->db_name),
        );

        $result = $this->runProcess([
            LocalDocker::binary(), 'exec', $sidecar, 'sh', '-c', $shellCmd,
        ], timeout: 15);

        return $result['success'] && trim((string) $result['output']) === '1';
    }

    private function hasSuccessfulDdevDatabasePush(Environment $env): bool
    {
        return Action::query()
            ->where('environment_id', $env->id)
            ->where('type', 'sync')
            ->where('status', 'success')
            ->where('metadata->source', 'ddev_api')
            ->where('metadata->ddev_action', 'push_database')
            ->exists();
    }

    private function volumeName(Site $site, Environment $env): string
    {
        if (is_string($env->server_path) && str_starts_with($env->server_path, 'lifna-') && str_ends_with($env->server_path, '-data')) {
            return $env->server_path;
        }

        return 'lifna-' . $site->slug . '-' . $env->slug . '-' . $site->id . '-data';
    }

    private function mariadbVolumeName(Site $site): string
    {
        return 'lifna-' . $site->slug . '-db-' . $site->id . '-data';
    }

    private function siteUsesLegacyEnvironmentVolumes(Site $site): bool
    {
        foreach (Environment::withTrashed()->where('site_id', $site->id)->get(['server_path']) as $env) {
            if (is_string($env->server_path) && ! str_contains($env->server_path, '-' . $site->id . '-data')) {
                return true;
            }
        }

        return false;
    }

    public function phpVersionFor(Environment $env): string
    {
        $supported = config('lifna.supported_php_versions', ['8.4']);
        $version = $env->phpVersion();

        return in_array($version, $supported, true) ? $version : config('lifna.default_php_version', '8.4');
    }

    public function runnerImageFor(Environment $env): string
    {
        $version = $this->phpVersionFor($env);
        $images = config('lifna.docker.runner_images', []);

        return $images[$version] ?? config('lifna.docker.runner_image', 'ghcr.io/lifnaio/drupal-runner:1.0');
    }

    private function hostnameFor(Site $site, Environment $env): string
    {
        $domain = $this->domainFor($env);

        return match ($env->type) {
            'production' => $site->slug . '.' . $domain,
            'development' => 'develop.' . $site->slug . '.' . $domain,
            default => $env->slug . '.' . $site->slug . '.' . $domain,
        };
    }

    private function domainFor(Environment $env): string
    {
        if ($env->type === 'update') {
            return config()->string('lifna.test_site_domain', 'lifna.site');
        }
        $podDomain = config('lifna.pod.domain');
        if (is_string($podDomain) && $podDomain !== '' && $env->server !== null && ! $env->server->isLocal()) {
            return $podDomain;
        }

        return config()->string('lifna.domain');
    }

    private function urlFor(string $host): string
    {
        $isLocal = str_ends_with($this->domainFromHost($host), '.test');
        $scheme = $isLocal ? 'http' : 'https';
        $port = $isLocal ? ':' . config('lifna.local_port') : '';

        return "{$scheme}://{$host}{$port}";
    }

    private function domainFromHost(string $host): string
    {
        $testSiteDomain = config('lifna.test_site_domain', 'lifna.site');

        if (str_ends_with($host, '.' . $testSiteDomain)) {
            return $testSiteDomain;
        }
        $podDomain = config('lifna.pod.domain');
        if (is_string($podDomain) && $podDomain !== '' && str_ends_with($host, '.' . $podDomain)) {
            return $podDomain;
        }

        return config('lifna.domain');
    }

    private function generateAdminPassword(Environment $env): string
    {
        // Stable per-environment seed so re-runs match. Stored only in the container env.
        return substr(sha1('lifna-admin:' . $env->id . ':' . config('app.key')), 0, 16);
    }

    private function ensureNetwork(): void
    {
        $network = config('lifna.docker.network');
        $check = $this->runProcess([LocalDocker::binary(), 'network', 'inspect', $network], timeout: 5);
        if ($check['success']) {
            return;
        }
        $this->runProcess([LocalDocker::binary(), 'network', 'create', $network], timeout: 10);
    }

    public function siteNetworkFor(Site $site): string
    {
        return 'lifna-' . $site->slug . '-net';
    }

    /**
     * Give the site its own Docker network, the way Pods do. On the shared network any
     * tenant's PHP could reach every other site's database, Redis and Meilisearch, and the
     * shell broker that holds the Docker socket. Traefik joins each site network to route in.
     * Moves the site's existing containers across, so it is safe to run on live sites.
     *
     * @return array{success: bool, output: string, exit_code: int}
     */
    public function isolateSiteNetwork(Site $site): array
    {
        $network = $this->siteNetworkFor($site);
        $output = [];

        if (! $this->runProcess([LocalDocker::binary(), 'network', 'inspect', $network], timeout: 5)['success']) {
            $create = $this->runProcess([
                LocalDocker::binary(), 'network', 'create',
                '--label', "lifna.site={$site->slug}", '--label', "lifna.site_id={$site->id}",
                $network,
            ], timeout: 10);
            if (! $create['success']) {
                return ['success' => false, 'output' => "Could not create {$network}: " . trim($create['output']), 'exit_code' => $create['exit_code']];
            }
            $output[] = "Created {$network}.";
        }

        $router = $this->joinNetwork($network, self::ROUTER_CONTAINER);
        if (! $router['success']) {
            return ['success' => false, 'output' => "Could not connect the router to {$network}: " . trim($router['output']), 'exit_code' => $router['exit_code']];
        }

        $list = $this->runProcess([
            LocalDocker::binary(), 'ps', '-a', '--filter', "label=lifna.site={$site->slug}", '--format', '{{.Names}}',
        ], timeout: 10);
        $containers = array_values(array_filter(array_map(trim(...), explode("\n", $list['success'] ? $list['output'] : ''))));

        // Join every container first so names keep resolving while the shared network is dropped.
        foreach ($containers as $container) {
            $join = $this->joinNetwork($network, $container);
            if (! $join['success']) {
                return ['success' => false, 'output' => "Could not connect {$container} to {$network}: " . trim($join['output']), 'exit_code' => $join['exit_code']];
            }
        }
        $shared = config()->string('lifna.docker.network');
        foreach ($containers as $container) {
            $leave = $this->runProcess([LocalDocker::binary(), 'network', 'disconnect', $shared, $container], timeout: 15);
            if ($leave['success']) {
                $output[] = "Moved {$container} off {$shared}.";
            }
        }

        $this->isolatedSites[$site->id] = true;

        return ['success' => true, 'output' => $output === [] ? "{$site->slug} is already isolated." : implode("\n", $output), 'exit_code' => 0];
    }

    private function siteNetwork(Site $site): string
    {
        if (! isset($this->isolatedSites[$site->id])) {
            $this->ensureNetwork();
            $result = $this->isolateSiteNetwork($site);
            if (! $result['success']) {
                Log::warning("[REAL] {$result['output']}", ['site' => $site->slug]);
            }
        }

        return $this->siteNetworkFor($site);
    }

    /**
     * @return array{success: bool, output: string, exit_code: int}
     */
    private function joinNetwork(string $network, string $container): array
    {
        $result = $this->runProcess([LocalDocker::binary(), 'network', 'connect', $network, $container], timeout: 15);
        if (! $result['success'] && str_contains(strtolower($result['output']), 'already exists')) {
            return ['success' => true, 'output' => '', 'exit_code' => 0];
        }

        return $result;
    }

    /**
     * Caps one site's container so it cannot starve the others on a shared host, and stops
     * setuid binaries raising privileges inside it.
     *
     * @return list<string>
     */
    private function environmentLimitArgs(): array
    {
        $args = ['--security-opt', 'no-new-privileges', '--pids-limit', (string) config()->integer('lifna.docker.environment_pids', 2048)];
        $memory = config('lifna.docker.environment_memory');
        if (is_string($memory) && $memory !== '') {
            $args[] = '--memory';
            $args[] = $memory;
            $args[] = '--memory-swap';
            $args[] = $memory;
        }

        return $args;
    }

    private function ensureVolume(string $name): void
    {
        $check = $this->runProcess([LocalDocker::binary(), 'volume', 'inspect', $name], timeout: 5);
        if ($check['success']) {
            return;
        }
        $this->runProcess([LocalDocker::binary(), 'volume', 'create', $name], timeout: 10);
    }

    private function dockerRm(string $container): void
    {
        $this->runProcess([LocalDocker::binary(), 'rm', '-f', $container], timeout: 30);
    }

    private function waitForHealthy(string $container, int $attempts, int $sleepSeconds): bool
    {
        for ($i = 1; $i <= $attempts; $i++) {
            $status = $this->runProcess([
                LocalDocker::binary(), 'inspect',
                '--format', '{{.State.Health.Status}}',
                $container,
            ], timeout: 5);

            $value = trim((string) $status['output']);
            if ($value === 'healthy') {
                Log::info("[REAL] Container {$container} healthy after {$i} attempts.");

                return true;
            }
            if ($value === 'unhealthy') {
                Log::warning("[REAL] Container {$container} reported unhealthy.");

                return false;
            }
            sleep($sleepSeconds);
        }

        Log::warning("[REAL] Container {$container} did not become healthy in time.");

        return false;
    }

    private function waitForContainerPath(string $container, string $path, int $attempts, int $sleepSeconds): bool
    {
        for ($i = 1; $i <= $attempts; $i++) {
            $check = $this->runProcess([
                LocalDocker::binary(), 'exec', $container, 'test', '-d', $path,
            ], timeout: 5);

            if ($check['success']) {
                return true;
            }

            sleep($sleepSeconds);
        }

        Log::warning("[REAL] Container {$container} did not create {$path} in time.");

        return false;
    }

    private function waitForDrupalDocroot(string $container, int $attempts, int $sleepSeconds): ?string
    {
        for ($i = 1; $i <= $attempts; $i++) {
            $check = $this->runProcess([
                LocalDocker::binary(), 'exec', $container,
                'sh', '-c', <<<'SH'
composer_docroot="$(php -r '
$composer = "/var/www/html/composer.json";
if (! is_file($composer)) {
    exit(0);
}
$json = json_decode(file_get_contents($composer), true);
$root = $json["extra"]["drupal-scaffold"]["locations"]["web-root"] ?? "";
if (! is_string($root) || $root === "") {
    exit(0);
}
$parts = array_filter(explode("/", trim($root, "/")), fn ($part) => $part !== "" && $part !== ".");
if (in_array("..", $parts, true)) {
    exit(0);
}
$root = implode("/", $parts);
echo $root === "" || $root === "." ? "/var/www/html" : "/var/www/html/" . $root;
' 2>/dev/null || true)"
if [ -n "${composer_docroot}" ] && [ -f "${composer_docroot}/index.php" ] && [ -d "${composer_docroot}/core" ]; then
    printf '%s' "${composer_docroot}"
    exit 0
fi

for docroot in /var/www/html/web /var/www/html/public_html /var/www/html; do
    if [ -f "${docroot}/index.php" ] && [ -d "${docroot}/core" ]; then
        printf '%s' "${docroot}"
        exit 0
    fi
done
exit 1
SH,
            ], timeout: 5);

            if ($check['success']) {
                $docroot = trim((string) $check['output']);
                if ($this->isDrupalDocrootPath($docroot)) {
                    return $docroot;
                }
            }

            sleep($sleepSeconds);
        }

        Log::warning("[REAL] Container {$container} did not create a Drupal document root in time.");

        return null;
    }

    private function drupalDocrootFor(Environment $env): string
    {
        $site = $env->site;
        if (! $site instanceof Site) {
            return '/var/www/html/web';
        }

        $docroot = $this->waitForDrupalDocroot($this->containerName($site, $env), attempts: 1, sleepSeconds: 0);
        if ($docroot !== null) {
            $this->rememberDrupalDocroot($env, $docroot);

            return $docroot;
        }

        return $this->storedDrupalDocroot($env) ?? '/var/www/html/web';
    }

    private function rememberDrupalDocroot(Environment $env, string $docroot): void
    {
        if ($env->drupal_docroot !== $docroot) {
            $env->update(['drupal_docroot' => $docroot]);
        }
    }

    private function storedDrupalDocroot(Environment $env): ?string
    {
        $docroot = $env->drupal_docroot;

        return is_string($docroot) && $this->isDrupalDocrootPath($docroot) ? $docroot : null;
    }

    private function isDrupalDocrootPath(string $docroot): bool
    {
        return $docroot === '/var/www/html'
            || (str_starts_with($docroot, '/var/www/html/') && ! str_contains($docroot, '/..'));
    }

    private function containerLogs(string $container): string
    {
        $logs = $this->runProcess([
            LocalDocker::binary(), 'logs', '--tail', '2000', $container,
        ], timeout: 10);

        return $this->summariseContainerLogs((string) $logs['output']);
    }

    // Health-check requests arrive every 10 seconds and would push the first-boot
    // error out of any tail, so only Lifna and error output is kept.
    public function summariseContainerLogs(string $output): string
    {
        $lines = array_values(array_filter(
            preg_split('/\R/', $output) ?: [],
            fn (string $line): bool => trim($line) !== '' && ! str_contains($line, 'lifna-healthz') && ! preg_match('/"(GET|HEAD|POST) \//', $line),
        ));
        if ($lines === []) {
            return 'No container logs were available.';
        }

        return "Recent container logs:\n" . implode("\n", array_slice($lines, -40));
    }

    private function composerAuditPackages(string $container): array
    {
        $audit = $this->runProcess([
            LocalDocker::binary(), 'exec', '-u', 'www-data', '-w', '/var/www/html',
            $container, 'composer', 'audit', '--format=json',
        ], timeout: 180);

        $payload = $this->decodeComposerJson($audit['output']);
        $advisories = $payload['advisories'] ?? [];

        return is_array($advisories) ? array_keys($advisories) : [];
    }

    /**
     * @return array<int, string>
     */
    private function drupalSecurityUpdatePackages(string $container): array
    {
        $security = $this->runProcess([
            LocalDocker::binary(), 'exec', '-u', 'www-data', '-w', '/var/www/html',
            $container, 'vendor/bin/drush', 'pm:security', '--format=json',
        ], timeout: 180);

        $projects = $this->drupalSecurityProjectsFromJson($security['output']);
        if ($projects === []) {
            $projects = $this->drupalSecurityProjectsFromText($security['output']);
        }

        return $this->drupalProjectsToComposerPackages($projects);
    }

    /**
     * @return array<int, string>
     */
    private function drupalUpdateStatusSecurityPackages(string $container): array
    {
        $code = <<<'PHP'
if (!\Drupal::moduleHandler()->moduleExists('update')) {
    echo json_encode([]);
    return;
}

\Drupal::moduleHandler()->loadInclude('update', 'inc', 'update.compare');
if (!function_exists('update_get_available') || !function_exists('update_calculate_project_data')) {
    echo json_encode([]);
    return;
}

$projects = [];
foreach (update_calculate_project_data(update_get_available(TRUE)) as $project => $info) {
    $status = (int) ($info['status'] ?? 0);
    $securityUpdates = $info['security updates'] ?? [];
    $notSecureStatuses = [];

    if (defined('UPDATE_NOT_SECURE')) {
        $notSecureStatuses[] = (int) constant('UPDATE_NOT_SECURE');
    }

    if (class_exists('\Drupal\update\UpdateManagerInterface')) {
        $notSecureStatuses[] = (int) \Drupal\update\UpdateManagerInterface::NOT_SECURE;
    }

    if (in_array($status, $notSecureStatuses, true) || !empty($securityUpdates)) {
        $projects[] = [
            'project' => $project,
            'name' => $info['name'] ?? $project,
            'existing_version' => $info['existing_version'] ?? null,
            'recommended' => $info['recommended'] ?? null,
        ];
    }
}

echo json_encode($projects);
PHP;

        $security = $this->runProcess([
            LocalDocker::binary(), 'exec', '-u', 'www-data', '-w', '/var/www/html',
            $container, 'vendor/bin/drush', 'php:eval', $code,
        ], timeout: 180);

        return $this->drupalProjectsToComposerPackages(
            $this->drupalSecurityProjectsFromJson($security['output']),
        );
    }

    /**
     * @return array<int, string>
     */
    private function drupalSecurityProjectsFromJson(string $output): array
    {
        $payload = $this->decodeComposerJson($output);
        if ($payload === []) {
            return [];
        }

        $projects = [];
        foreach ($payload as $key => $row) {
            if (is_string($key) && ! is_numeric($key)) {
                $projects[] = $key;
            }

            if (! is_array($row)) {
                continue;
            }

            foreach (['project', 'project_name', 'name', 'machine_name'] as $field) {
                if (isset($row[$field]) && is_scalar($row[$field])) {
                    $projects[] = (string) $row[$field];
                }
            }
        }

        return array_values(array_unique(array_filter($projects)));
    }

    /**
     * @return array<int, string>
     */
    private function drupalSecurityProjectsFromText(string $output): array
    {
        $projects = [];
        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (str_starts_with($line, '[')) {
                continue;
            }

            if (preg_match('/^([a-z0-9_]+)\s+/', $line, $matches) === 1) {
                $projects[] = $matches[1];
            }
        }

        return array_values(array_unique($projects));
    }

    /**
     * @param  array<int, string>  $projects
     * @return array<int, string>
     */
    private function drupalProjectsToComposerPackages(array $projects): array
    {
        $packages = [];
        foreach ($projects as $project) {
            $project = strtolower(trim((string) $project));
            if ($project === '') {
                continue;
            }

            if (in_array($project, ['drupal', 'core', 'drupal core'], true)) {
                $packages[] = 'drupal/core';
                $packages[] = 'drupal/core-recommended';

                continue;
            }

            $project = str_replace(' ', '_', $project);
            $packages[] = str_starts_with($project, 'drupal/') ? $project : 'drupal/' . $project;
        }

        return array_values(array_unique($packages));
    }

    private function decodeComposerJson(string $output): array
    {
        $objectStart = strpos($output, '{');
        $arrayStart = strpos($output, '[');
        $starts = array_filter([$objectStart, $arrayStart], static fn (int|false $position): bool => $position !== false);
        sort($starts);

        foreach ($starts as $start) {
            $payload = json_decode(substr($output, $start), true);
            if (is_array($payload)) {
                return $payload;
            }
        }

        return [];
    }

    /**
     * @param  array<string, string>  $env
     * @return array{success: bool, output: string, exit_code: int}
     */
    private function runProcess(array $args, int $timeout = 60, bool $stdoutOnlyOnSuccess = false, array $env = []): array
    {
        $process = new Process($args, null, $env === [] ? null : $env);
        $process->setTimeout($timeout);

        try {
            $process->run();
        } catch (\Throwable $e) {
            return [
                'success' => false,
                'output' => $this->sanitiseLogOutput($e->getMessage()),
                'exit_code' => 1,
            ];
        }

        $output = $stdoutOnlyOnSuccess && $process->isSuccessful()
            ? $process->getOutput()
            : $process->getOutput() . $process->getErrorOutput();

        return [
            'success' => $process->isSuccessful(),
            'output' => $stdoutOnlyOnSuccess && $process->isSuccessful()
                ? $output
                : $this->sanitiseLogOutput($output),
            'exit_code' => $process->getExitCode() ?? 1,
        ];
    }
}
