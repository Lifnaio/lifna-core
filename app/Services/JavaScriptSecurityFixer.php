<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Environment;
use App\Models\SecurityFinding;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Throwable;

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
     * @return array{unresolved: Collection<int, SecurityFinding>, versions: array<string, list<string>>, report: array{lockfiles: list<string>, packages: int, advisories: list<array{package: string, version: string, advisory_id: string, title: string, severity: string, vulnerable_versions: string, url: string|null, lockfiles: list<string>}>}}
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

    /**
     * For advisories `fix()` could not clear because a parent package's range holds the
     * vulnerable version (svg-sprite → svgo → css-select → css-what), raises each package to
     * its first release outside every advisory range: a direct dependency's own range, or an
     * npm override / Yarn resolution otherwise. `npm audit fix --force` is no substitute: it
     * happily downgrades the parent to an ancient major instead.
     *
     * @param  Collection<int, SecurityFinding>  $findings  the ones still reported after fix()
     * @param  array{advisories: list<array{package: string, version: string, vulnerable_versions: string}>}  $report
     * @return array{pins: list<string>, committable: list<string>, success: bool, output: string}
     */
    public function pin(Environment $environment, Collection $findings, array $report): array
    {
        $ranges = [];
        $installed = [];
        foreach ($report['advisories'] as $advisory) {
            $ranges[$advisory['package']][] = $advisory['vulnerable_versions'];
            $installed[$advisory['package']][] = $advisory['version'];
        }

        $pinsByLockfile = [];
        $fixedVersions = [];
        foreach ($findings as $finding) {
            $package = $finding->package;
            if (! array_key_exists($package, $fixedVersions)) {
                $fixedVersions[$package] = $this->firstFixedRelease($package, $installed[$package] ?? [(string) $finding->installed_version], $ranges[$package] ?? [(string) $finding->affected_versions]);
            }
            if ($fixedVersions[$package] === null) {
                continue;
            }
            foreach ($finding->lockfilePaths() as $lockfile) {
                $pinsByLockfile[$lockfile][$package] = $fixedVersions[$package];
            }
        }
        ksort($pinsByLockfile);

        $pins = [];
        $committable = [];
        $outputs = [];
        $success = true;
        foreach ($pinsByLockfile as $lockfile => $packages) {
            $directory = dirname($lockfile);
            $manifest = ($directory === '.' ? '' : $directory . '/') . 'package.json';
            $committable[] = $lockfile;
            $committable[] = $manifest;
            $yarn = str_ends_with($lockfile, 'yarn.lock');
            foreach ($packages as $package => $version) {
                $from = implode(', ', array_unique($installed[$package] ?? []));
                $pins[] = "{$package}: {$from} → ^{$version} (" . ($yarn ? 'Yarn resolution' : 'npm override') . " in {$manifest})";
            }
            $result = $this->provisioner->runBuildCommand($environment, $this->pinCommand($environment, $lockfile, $packages));
            $success = $success && ($result['success'] ?? false);
            $output = $result['output'] ?? '';
            $outputs[] = "$ {$lockfile}\n" . trim(is_scalar($output) ? (string) $output : '');
        }

        return ['pins' => $pins, 'committable' => array_values(array_unique($committable)), 'success' => $success, 'output' => implode("\n\n", $outputs)];
    }

    /**
     * Installs from the updated lockfile and runs the package's own `build` script, so a
     * raised major that breaks the theme build is caught before anyone reviews the PR.
     * Dependency install scripts still never run.
     *
     * @param  list<string>  $lockfiles
     * @return array{ran: bool, success: bool, output: string}
     */
    public function build(Environment $environment, array $lockfiles): array
    {
        $ran = false;
        $success = true;
        $outputs = [];
        foreach (array_unique($lockfiles) as $lockfile) {
            $directory = dirname($lockfile);
            $cd = 'cd ' . escapeshellarg($directory) . ' && ';
            $hasBuild = $this->provisioner->runBuildCommand($environment, $cd . 'php -r ' . escapeshellarg('exit(isset(json_decode((string) file_get_contents("package.json"))->scripts->build) ? 0 : 1);'));
            if (! ($hasBuild['success'] ?? false)) {
                continue;
            }

            $ran = true;
            $result = $this->provisioner->runBuildCommand($environment, $cd . $this->buildCommand($environment, $lockfile));
            $success = $success && ($result['success'] ?? false);
            $output = $result['output'] ?? '';
            $outputs[] = "$ {$directory}\n" . trim(is_scalar($output) ? (string) $output : '');
        }

        return ['ran' => $ran, 'success' => $success, 'output' => $ran ? implode("\n\n", $outputs) : 'No package.json with a build script.'];
    }

    /**
     * @param  list<string>  $installed
     * @param  list<string>  $ranges
     */
    private function firstFixedRelease(string $package, array $installed, array $ranges): ?string
    {
        try {
            $response = Http::timeout(30)
                ->withHeaders(['Accept' => 'application/vnd.npm.install-v1+json'])
                ->get(rtrim(config()->string('lifna.dependency_checks.npm_registry_url'), '/') . '/' . str_replace('/', '%2F', $package));
        } catch (Throwable) {
            return null;
        }
        $versions = $response->successful() && is_array($response->json('versions')) ? $response->json('versions') : [];

        $floor = '0.0.0';
        foreach ($installed as $version) {
            $floor = version_compare($version, $floor, '>') ? $version : $floor;
        }

        $candidates = array_filter(array_keys($versions), fn (int|string $version): bool => preg_match('/^\d+\.\d+\.\d+$/', (string) $version) === 1
            && version_compare((string) $version, $floor, '>')
            && ! (is_array($versions[$version]) && isset($versions[$version]['deprecated'])));
        usort($candidates, fn (int|string $a, int|string $b): int => version_compare((string) $a, (string) $b));

        foreach ($candidates as $version) {
            $vulnerable = array_filter($ranges, fn (string $range): bool => $this->audit->satisfies((string) $version, $range));
            if ($vulnerable === []) {
                return (string) $version;
            }
        }

        return null;
    }

    /** @param array<string, string> $packages name => version */
    private function pinCommand(Environment $environment, string $lockfile, array $packages): string
    {
        $cd = 'cd ' . escapeshellarg(dirname($lockfile)) . ' && ';
        $yarn = str_ends_with($lockfile, 'yarn.lock');
        $pins = implode(' ', array_map(fn (string $name, string $version): string => escapeshellarg("{$name}=^{$version}"), array_keys($packages), $packages));
        $pin = 'php -r ' . escapeshellarg($this->script('package-json-pin.php')) . ' package.json ' . ($yarn ? 'resolutions' : 'overrides') . ' ' . $pins;

        if (! $yarn) {
            return $cd . $pin . ' && npm install --package-lock-only --ignore-scripts --no-audit --no-fund 2>&1';
        }

        if ($this->isYarnBerry($environment, $lockfile)) {
            return $cd . $pin . ' && COREPACK_ENABLE_DOWNLOAD_PROMPT=0 YARN_ENABLE_SCRIPTS=0 npx --yes corepack yarn install --mode=update-lockfile 2>&1';
        }

        $names = implode(' ', array_map(escapeshellarg(...), array_keys($packages)));

        return $cd . $pin . ' && php -r ' . escapeshellarg($this->script('yarn-lock-forget.php')) . ' yarn.lock ' . $names
            . ' && npx --yes ' . self::YARN_CLASSIC . ' install --ignore-scripts --non-interactive --no-progress 2>&1';
    }

    private function buildCommand(Environment $environment, string $lockfile): string
    {
        if (! str_ends_with($lockfile, 'yarn.lock')) {
            return 'npm ci --ignore-scripts --no-audit --no-fund 2>&1 && npm run build 2>&1';
        }

        if ($this->isYarnBerry($environment, $lockfile)) {
            return 'export COREPACK_ENABLE_DOWNLOAD_PROMPT=0 YARN_ENABLE_SCRIPTS=0 && npx --yes corepack yarn install --immutable 2>&1 && npx --yes corepack yarn run build 2>&1';
        }

        return 'npx --yes ' . self::YARN_CLASSIC . ' install --frozen-lockfile --ignore-scripts --non-interactive --no-progress 2>&1 && npx --yes ' . self::YARN_CLASSIC . ' run build 2>&1';
    }

    private function script(string $name): string
    {
        return (string) preg_replace('/^<\?php\s*/', '', (string) file_get_contents(resource_path("scripts/{$name}")));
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

        return $cd . 'php -r ' . escapeshellarg($this->script('yarn-lock-forget.php')) . ' yarn.lock ' . $names
            . ' && npx --yes ' . self::YARN_CLASSIC . ' install --ignore-scripts --non-interactive --no-progress 2>&1';
    }

    private function isYarnBerry(Environment $environment, string $lockfile): bool
    {
        $check = $this->provisioner->runBuildCommand($environment, 'grep -q "^__metadata:" ' . escapeshellarg($lockfile));

        return $check['success'] ?? false;
    }
}
