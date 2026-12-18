<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Environment;
use App\Models\SecurityFinding;
use Illuminate\Support\Collection;

class JavaScriptSecurityFixer
{
    // Pinned so a security run never picks up a new Yarn 1 release mid-flight.
    private const string YARN_CLASSIC = 'yarn@1.22.22';

    public function __construct(
        private readonly SiteProvisioningService $provisioner,
        private readonly DependencyCheckService $dependencies,
        private readonly JavaScriptAuditService $audit,
    ) {}

    /**
     * Updates the vulnerable packages inside each affected lockfile, staying within the
     * ranges package.json allows: `npm audit fix`, `yarn up -R` (Yarn 2+), or re-resolving
     * the packages for Yarn 1. Install scripts never run.
     *
     * @param  Collection<int, SecurityFinding>  $findings
     * @return array{committable: list<string>, success: bool, output: string}
     */
    public function fix(Environment $environment, Collection $findings): array
    {
        $packagesByLockfile = [];
        foreach ($findings as $finding) {
            foreach ($finding->lockfilePaths() as $lockfile) {
                $packagesByLockfile[$lockfile][$finding->package] = true;
            }
        }
        ksort($packagesByLockfile);

        $committable = [];
        $outputs = [];
        $success = true;
        foreach ($packagesByLockfile as $lockfile => $packages) {
            $directory = dirname($lockfile);
            $committable[] = $lockfile;
            $committable[] = ($directory === '.' ? '' : $directory . '/') . 'package.json';
            $result = $this->provisioner->runBuildCommand($environment, $this->command($environment, $lockfile, array_keys($packages)));
            $success = $success && ($result['success'] ?? false);
            $output = $result['output'] ?? '';
            $outputs[] = "$ {$lockfile}\n" . trim(is_scalar($output) ? (string) $output : '');
        }

        return ['committable' => array_values(array_unique($committable)), 'success' => $success, 'output' => implode("\n\n", $outputs)];
    }

    /**
     * Audits the environment's lockfiles again and returns the findings whose advisory is
     * still reported, with the version each fixed package moved to.
     *
     * @param  Collection<int, SecurityFinding>  $findings
     * @return array{unresolved: Collection<int, SecurityFinding>, versions: array<string, list<string>>, report: array<string, mixed>}
     */
    public function verify(Environment $environment, Collection $findings): array
    {
        $inventory = $this->dependencies->inventory($environment);
        $report = $this->audit->audit($inventory['lockfiles']);
        $stillReported = [];
        foreach ($report['advisories'] as $advisory) {
            $stillReported[$advisory['package'] . '|npm-' . $advisory['advisory_id']] = true;
        }

        $parser = new JavaScriptLockfileParser;
        $versions = [];
        foreach ($inventory['lockfiles'] as $path => $contents) {
            foreach ($parser->packages($path, $contents) as $name => $packageVersions) {
                $versions[$name] = array_values(array_unique([...$versions[$name] ?? [], ...$packageVersions]));
            }
        }

        return [
            'unresolved' => $findings->filter(fn (SecurityFinding $finding): bool => isset($stillReported[$finding->package . '|' . $finding->advisory_id]))->values(),
            'versions' => $versions,
            'report' => $report,
        ];
    }

    /** @param list<string> $packages */
    private function command(Environment $environment, string $lockfile, array $packages): string
    {
        $directory = dirname($lockfile);
        $cd = 'cd ' . escapeshellarg($directory) . ' && ';
        $names = implode(' ', array_map(escapeshellarg(...), $packages));

        if (! str_ends_with($lockfile, 'yarn.lock')) {
            return $cd . 'npm audit fix --package-lock-only --ignore-scripts --no-fund 2>&1';
        }

        if ($this->isYarnBerry($environment, $lockfile)) {
            return $cd . 'COREPACK_ENABLE_DOWNLOAD_PROMPT=0 YARN_ENABLE_SCRIPTS=0 npx --yes corepack yarn up -R ' . $names . ' --mode=update-lockfile 2>&1';
        }

        $forget = (string) preg_replace('/^<\?php\s*/', '', (string) file_get_contents(resource_path('scripts/yarn-lock-forget.php')));

        return $cd . 'php -r ' . escapeshellarg($forget) . ' yarn.lock ' . $names
            . ' && npx --yes ' . self::YARN_CLASSIC . ' install --ignore-scripts --non-interactive --no-progress 2>&1';
    }

    private function isYarnBerry(Environment $environment, string $lockfile): bool
    {
        $check = $this->provisioner->runBuildCommand($environment, 'grep -q "^__metadata:" ' . escapeshellarg($lockfile));

        return $check['success'] ?? false;
    }
}
