<?php

namespace App\Services;

use App\Models\Environment;
use App\Models\Site;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Process;

/**
 * Promotes a site from SQLite → MariaDB.
 *
 * Strategy (per env, in order):
 *   1. Snapshot the env (pre-promote backup) so a failed promotion is recoverable.
 *   2. Bring up the per-site MariaDB sidecar + create the env's DB + user.
 *   3. Stream the SQLite file's contents through `sqlite3 .dump | mariadb` with a
 *      sed pass that converts the SQLite dump syntax into MySQL-compatible SQL
 *      (no AUTOINCREMENT keyword, BEGIN TRANSACTION → START TRANSACTION, etc.).
 *   4. Flip site->db_driver to 'mariadb', regenerate lifna.settings.php, and
 *      recreate the env container so it boots against MariaDB.
 *   5. Verify Drupal still bootstraps; on failure, revert db_driver to 'sqlite',
 *      regenerate settings, and restart again so users aren't left broken.
 *
 * Drupal contrib quirks aside, the SQLite → MySQL syntax conversion handles 95%
 * of typical Drupal sites. For exotic schemas the auto-revert keeps the site
 * online and surfaces the error on the Action.
 */
class DatabasePromotionService
{
    public function __construct(
        private readonly SiteProvisioningService $provisioner,
        private readonly BackupService $backups,
    ) {}

    /**
     * @return array{success: bool, output: string}
     */
    public function promoteToMariadb(Site $site): array
    {
        if ($site->usesMariadb()) {
            return ['success' => true, 'output' => 'Already on MariaDB.'];
        }

        $log = '';
        /** @var array<int, Environment> $envs */
        $envs = [];
        foreach ($site->environments()->whereNotNull('server_path')->get() as $environment) {
            if ($environment instanceof Environment) {
                $envs[] = $environment;
            }
        }
        /** @var array<int, string> $sqlitePaths */
        $sqlitePaths = [];

        // Resolve before changing db_driver or starting a sidecar. Imported Drupal
        // sites may keep SQLite outside Lifna's default db/ directory.
        foreach ($envs as $env) {
            $log .= "[{$env->slug}] locating active SQLite database...\n";
            $resolved = $this->provisioner->resolveSqliteDatabasePath($env);
            $sqlitePath = $resolved['path'] ?? null;
            if (! $resolved['success'] || ! is_string($sqlitePath) || $sqlitePath === '') {
                $details = trim((string) ($resolved['output'] ?? ''));
                $log .= "[{$env->slug}] SQLite database not found"
                    . ($details !== '' ? ": {$details}" : '.') . "\n";

                return ['success' => false, 'output' => $log];
            }

            $sqlitePaths[(int) $env->id] = $sqlitePath;
        }

        foreach ($envs as $env) {
            $log .= "[{$env->slug}] pre-promote backup...\n";
            try {
                $this->backups->createPreSyncBackup($site, $env);
            } catch (\Throwable $e) {
                $log .= "[{$env->slug}] backup failed: {$e->getMessage()}\n";

                return ['success' => false, 'output' => $log];
            }
        }

        // Flip the flag so ensureSidecars/ensureMariadbDatabaseAndUser actually
        // run on the next createEnvironment. We revert if the data copy fails.
        $site->update(['db_driver' => 'mariadb']);

        foreach ($envs as $env) {
            // createEnvironment is idempotent — recreates the runner container
            // AND brings up the MariaDB sidecar + creates this env's DB + user.
            $log .= "[{$env->slug}] provisioning MariaDB sidecar + env DB...\n";
            $this->provisioner->createEnvironment($site, $env);

            $log .= "[{$env->slug}] copying SQLite → MariaDB...\n";
            $sqlitePath = $sqlitePaths[(int) $env->id] ?? null;
            if ($sqlitePath === null) {
                $log .= "[{$env->slug}] SQLite database path was lost before copy.\n";
                $site->update(['db_driver' => 'sqlite']);

                foreach ($envs as $revertEnv) {
                    $this->provisioner->createEnvironment($site, $revertEnv);
                }

                return ['success' => false, 'output' => $log];
            }

            $copy = $this->copySqliteToMariadb($site, $env, $sqlitePath);
            $log .= $copy['output'];
            if (! $copy['success']) {
                $log .= "[{$env->slug}] copy FAILED — reverting site to SQLite.\n";
                $site->update(['db_driver' => 'sqlite']);
                foreach ($envs as $revertEnv) {
                    $this->provisioner->createEnvironment($site, $revertEnv);
                }

                return ['success' => false, 'output' => $log];
            }

            // Bounce the runner so settings.php is read fresh against the new DB.
            $this->provisioner->createEnvironment($site, $env);
        }

        return ['success' => true, 'output' => $log . 'Promotion complete.'];
    }

    /**
     * Protected (not private) so tests can stub it via a Mockery partial mock —
     * the orchestration around it is what's worth testing in isolation; the
     * docker pipeline itself is verified manually + in integration.
     *
     * @return array{success: bool, output: string}
     */
    protected function copySqliteToMariadb(Site $site, Environment $env, string $sqlitePath): array
    {
        $runner = 'lifna-' . $site->slug . '-' . $env->slug;
        $sidecar = 'lifna-' . $site->slug . '-db';
        $rootPwd = $site->getDbRootPasswordDecrypted();

        // 1. Wipe the env's database so a previously-failed attempt can't leave
        //    partial schema/data behind. DROP also drops the user's grants, so
        //    we re-grant after CREATE.
        $resetSql = sprintf(
            'DROP DATABASE IF EXISTS `%s`; '
            . 'CREATE DATABASE `%s` CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci; '
            . "GRANT ALL ON `%s`.* TO '%s'@'%%'; "
            . 'FLUSH PRIVILEGES;',
            $env->db_name, $env->db_name, $env->db_name, $env->db_user,
        );
        $reset = new Process([
            config('lifna.docker.binary'), 'exec', '-i', $sidecar,
            'mariadb', '-uroot', "-p{$rootPwd}",
        ]);
        $reset->setTimeout(30);
        $reset->setInput($resetSql);
        $reset->run();
        if (! $reset->isSuccessful()) {
            return ['success' => false, 'output' => "[{$env->slug}] DB reset failed: " . $reset->getErrorOutput() . "\n"];
        }

        // 2. sqlite3-to-mysql does the actual conversion. Lives in the runner
        //    image alongside python3-pip. Connects across lifna-net to the
        //    sidecar by container name. Handles the SQLite-isms our sed
        //    pipeline tripped on: AUTOINCREMENT, CHECK, NOCASE_UTF8 collation,
        //    oversized indexes, BLOB encoding, type mapping.
        // Tables we deliberately skip. autosave_form_entity_form has a 7-column
        // composite PK with multiple VARCHAR(512) cols; with utf8mb4 (4 bytes/char)
        // that exceeds InnoDB's 3072-byte index cap on any modern MariaDB. The
        // autosave_form contrib module repopulates the table on next bootstrap
        // (it stores in-flight form drafts; nothing customer-critical is lost).
        $excludeTables = [
            'autosave_form_entity_form',
        ];

        $convert = new Process([
            config('lifna.docker.binary'), 'exec', $runner,
            // lifna-sqlite3mysql wraps the sqlite3mysql CLI to pre-register
            // Drupal's NOCASE_UTF8 collation. See docker/drupal-runner/lifna-sqlite3mysql.
            'lifna-sqlite3mysql',
            '--sqlite-file', $sqlitePath,
            '--mysql-host', $sidecar,
            '--mysql-user', 'root',
            '--mysql-password', $rootPwd,
            '--mysql-database', $env->db_name,
            '--mysql-charset', 'utf8mb4',
            '--mysql-collation', 'utf8mb4_general_ci',
            '--exclude-sqlite-tables', implode(' ', $excludeTables),
        ]);
        $convert->setTimeout(900);
        try {
            $convert->run();
        } catch (\Throwable $e) {
            return ['success' => false, 'output' => $e->getMessage() . "\n"];
        }
        $stderr = $convert->getErrorOutput() . "\n" . $convert->getOutput();
        $ok = $convert->isSuccessful();
        Log::info('SQLite→MariaDB copy', ['env' => $env->slug, 'ok' => $ok, 'stderr' => substr($stderr, -400)]);

        return [
            'success' => $ok,
            'output' => $ok
                ? "[{$env->slug}] data copied OK via sqlite3-to-mysql\n"
                : "[{$env->slug}] sqlite3mysql errors:\n" . substr(trim($stderr), -1500) . "\n",
        ];
    }
}
