<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Environment;
use App\Models\Site;
use App\Models\User;
use Closure;

/**
 * Per-environment build and deploy commands. Build commands run where the code is built
 * (the environment's own container for Git deploys, the isolated release builder for
 * artifacts); deploy commands run in the environment's container just before it goes live.
 * Both run as www-data through the provisioner, so they never reach Lifna or another site.
 */
class EnvironmentCommandService
{
    public const int MAX_LENGTH = 10_000;

    public const int MAX_LINES = 50;

    public function __construct(
        private readonly SiteProvisioningService $provisioner,
        private readonly ActionRecorder $recorder,
    ) {}

    /** @return list<string|Closure> */
    public static function scriptRules(): array
    {
        return ['string', 'max:' . self::MAX_LENGTH, function (string $attribute, mixed $value, Closure $fail): void {
            if (is_string($value) && preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1) {
                $fail('Commands can only contain printable text.');
            } elseif (is_string($value) && count(self::lines($value)) > self::MAX_LINES) {
                $fail('Use at most ' . self::MAX_LINES . ' commands. Move longer scripts into a file in your repository.');
            }
        }];
    }

    /** @return list<string> */
    public static function lines(string $script): array
    {
        $lines = [];
        foreach (preg_split('/\R/', $script) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '' && ! str_starts_with($line, '#')) {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    /** Saving the default text stores null, so the environment keeps following Lifna's defaults. */
    public static function normalise(?string $script, string $default): ?string
    {
        if ($script === null) {
            return null;
        }

        $lines = array_map(rtrim(...), preg_split('/\R/', $script) ?: []);
        $normalised = trim(implode("\n", $lines), "\n");

        return $normalised === $default ? null : $normalised;
    }

    /**
     * @param  bool|null  $inheritBuild  Whether to run the source environment's build commands instead; null leaves it as it is.
     * @param  bool|null  $inheritDeploy  The same for deploy commands, chosen separately.
     * @return bool Whether anything changed.
     */
    public function update(Environment $env, ?User $user, ?string $build, ?string $deploy, ?bool $inheritBuild = null, ?bool $inheritDeploy = null): bool
    {
        $build = self::normalise($build, Environment::DEFAULT_BUILD_COMMANDS);
        $deploy = self::normalise($deploy, Environment::DEFAULT_DEPLOY_COMMANDS);
        $hasSource = $env->source instanceof Environment;
        $inheritBuild = $hasSource && ($inheritBuild ?? $env->inherit_build_commands);
        $inheritDeploy = $hasSource && ($inheritDeploy ?? $env->inherit_deploy_commands);

        $changes = [];
        if ($build !== $env->build_commands) {
            $changes['build'] = 'Build commands' . ($build === null ? ' (reset to defaults)' : '') . ":\n"
                . self::diff($env->build_commands ?? Environment::DEFAULT_BUILD_COMMANDS, $build ?? Environment::DEFAULT_BUILD_COMMANDS);
        }
        if ($deploy !== $env->deploy_commands) {
            $changes['deploy'] = 'Deploy commands' . ($deploy === null ? ' (reset to defaults)' : '') . ":\n"
                . self::diff($env->deploy_commands ?? Environment::DEFAULT_DEPLOY_COMMANDS, $deploy ?? Environment::DEFAULT_DEPLOY_COMMANDS);
        }
        $source = $env->source?->name;
        foreach (['build' => [$inheritBuild, $env->inherit_build_commands], 'deploy' => [$inheritDeploy, $env->inherit_deploy_commands]] as $kind => [$now, $before]) {
            if ($now !== (bool) $before) {
                $changes["inherited {$kind}"] = $now ? "Now runs {$source}'s {$kind} commands." : "Now runs its own {$kind} commands.";
            }
        }
        if ($changes === []) {
            return false;
        }

        $names = implode(' and ', array_keys($changes));
        $site = $env->site;
        $action = $this->recorder->start('commands_change', $site instanceof Site ? $site : null, $env, $user, "Updated {$names} commands on {$env->name}");

        $env->update(['build_commands' => $build, 'deploy_commands' => $deploy, 'inherit_build_commands' => $inheritBuild, 'inherit_deploy_commands' => $inheritDeploy]);

        foreach ($changes as $log) {
            $action->appendLog($log);
        }
        $action->update(['metadata' => array_merge($action->metadata ?? [], ['changed' => array_keys($changes)])]);
        $action->succeed("Updated {$names} commands on {$env->name}. They apply from the next deploy.");

        return true;
    }

    /**
     * Runs a customised build script in the environment's container (Git deploys).
     *
     * @return array{success: bool, reason: ?string, failed_command: ?string, steps: list<array<string, mixed>>}
     */
    public function runBuild(Environment $env, Closure $appendLog, ?Closure $progress = null): array
    {
        $lines = self::lines($env->effectiveBuildCommands());

        // Matches what the default Composer step has always done: a --no-dev install over an old
        // vendor/ left dev packages behind on production (see "Fix production Composer installs").
        if (array_filter($lines, fn (string $line): bool => preg_match('/^composer\s+install\b/', $line) === 1) !== []) {
            $appendLog('Clearing vendor/ before composer install...');
            $this->provisioner->runBuildCommand($env, 'rm -rf vendor');
        }

        return $this->runLines($lines, 'build', $appendLog, $progress, fn (string $line): array => $this->provisioner->runBuildCommand($env, $line));
    }

    /**
     * Runs a customised deploy script in the environment's container.
     *
     * @return array{success: bool, reason: ?string, failed_command: ?string, steps: list<array<string, mixed>>}
     */
    public function runDeploy(Environment $env, Closure $appendLog, ?Closure $progress = null): array
    {
        $configHasFiles = null;

        return $this->runLines(
            self::lines($env->effectiveDeployCommands()),
            'deploy',
            $appendLog,
            $progress,
            function (string $line) use ($env, &$configHasFiles): ?array {
                // drush cim refuses an empty sync directory, which sites without exported config always have.
                if (preg_match('/^(?:vendor\/bin\/)?drush\s+(?:cim|config:import|config-import)\b/', $line) === 1) {
                    $configHasFiles ??= $this->configSyncHasFiles($env);
                    if (! $configHasFiles) {
                        return null;
                    }
                }

                return $this->provisioner->runDeployCommand($env, $line);
            },
        );
    }

    public function configSyncHasFiles(Environment $env): bool
    {
        $result = $this->provisioner->runDrushCommand($env, 'php:eval "echo (count(glob(DRUPAL_ROOT.\"/../config/sync/*.yml\")) > 0) ? 1 : 0;"');

        return trim((string) $result['output']) === '1';
    }

    /**
     * @param  list<string>  $lines
     * @param  Closure(string): (array{success: bool, output: mixed}|null)  $run  Returns null to skip the line.
     * @return array{success: bool, reason: ?string, failed_command: ?string, steps: list<array<string, mixed>>}
     */
    private function runLines(array $lines, string $phase, Closure $appendLog, ?Closure $progress, Closure $run): array
    {
        $steps = [];
        if ($lines === []) {
            $appendLog("No {$phase} commands to run.");
        }

        foreach ($lines as $line) {
            $appendLog('$ ' . $line);
            $progress?->__invoke("{$phase}: {$line}");

            $result = $run($line);
            if ($result === null) {
                $appendLog('Skipped: config/sync has no exported configuration to import.');
                $steps[] = ['step' => "{$phase}:{$line}", 'status' => 'skipped', 'reason' => 'config/sync is empty'];

                continue;
            }

            $output = trim(is_scalar($result['output']) ? (string) $result['output'] : '');
            $steps[] = ['step' => "{$phase}:{$line}", 'status' => $result['success'] ? 'ok' : 'failed', 'output' => $output];
            if ($output !== '') {
                $appendLog($output);
            }

            if (! $result['success']) {
                return [
                    'success' => false,
                    'reason' => "{$phase} command failed: " . mb_strimwidth($line, 0, 120, '…'),
                    'failed_command' => $line,
                    'steps' => $steps,
                ];
            }
        }

        return ['success' => true, 'reason' => null, 'failed_command' => null, 'steps' => $steps];
    }

    public static function diff(string $before, string $after): string
    {
        $old = preg_split('/\R/', $before) ?: [];
        $new = preg_split('/\R/', $after) ?: [];
        $out = [];
        foreach (array_diff($old, $new) as $line) {
            $out[] = '- ' . $line;
        }
        foreach ($new as $line) {
            $out[] = (in_array($line, $old, true) ? '  ' : '+ ') . $line;
        }

        return implode("\n", $out);
    }
}
