<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Environment;

/**
 * Advisories whose published version range is wider than the maintainers say, so Composer reports
 * releases that are not affected and no update can ever clear them.
 */
class AdvisoryExceptions
{
    /**
     * Match on the CVE, one package and the exact major the maintainers cleared, and link the statement.
     * A release is only cleared when its own advisory says so; end of life is reported separately.
     */
    private const array NOT_AFFECTED = [
        // "Drupal 10 core is not affected": https://www.drupal.org/sa-core-2026-011 (Composer's data says "<11.3.14").
        ['package' => 'drupal/core', 'cve' => 'CVE-2026-15917', 'major' => '10'],
    ];

    /**
     * @param  array<mixed>  $report  a Composer audit report
     * @param  callable(string): (string|null)  $installedVersion  only called for a package that may be cleared
     * @return array<mixed>
     */
    public function withoutFalsePositives(array $report, callable $installedVersion): array
    {
        foreach (self::NOT_AFFECTED as $exception) {
            $advisories = is_array($report['advisories'] ?? null) ? $report['advisories'][$exception['package']] ?? null : null;
            if (! is_array($advisories)) {
                continue;
            }
            $matches = array_filter($advisories, fn (mixed $advisory): bool => is_array($advisory) && ($advisory['cve'] ?? null) === $exception['cve']);
            if ($matches === []) {
                continue;
            }
            // An unknown version keeps the advisory: a false alarm is safer than a hidden vulnerability.
            if (preg_match('/^v?' . $exception['major'] . '\.\d/', $installedVersion($exception['package']) ?? '') !== 1) {
                continue;
            }

            $remaining = array_diff_key($advisories, $matches);
            if ($remaining === []) {
                unset($report['advisories'][$exception['package']]);
            } else {
                $report['advisories'][$exception['package']] = array_is_list($advisories) ? array_values($remaining) : $remaining;
            }
        }

        return $report;
    }

    /**
     * @param  array<mixed>  $report
     * @return array<mixed>
     */
    public function forEnvironment(array $report, SiteProvisioningService $provisioner, Environment $environment): array
    {
        return $this->withoutFalsePositives($report, function (string $package) use ($provisioner, $environment): ?string {
            $show = $provisioner->runBuildCommand($environment, 'composer show ' . escapeshellarg($package) . ' --format=json --no-interaction');
            $data = json_decode(is_scalar($show['output'] ?? null) ? (string) $show['output'] : '', true);
            $version = is_array($data) && is_array($data['versions'] ?? null) ? $data['versions'][0] ?? null : null;

            return ($show['success'] ?? false) && is_string($version) ? $version : null;
        });
    }

    /**
     * @param  array<mixed>  $report
     * @param  array<mixed>  $lock  a decoded composer.lock
     * @return array<mixed>
     */
    public function forLock(array $report, array $lock): array
    {
        return $this->withoutFalsePositives($report, function (string $package) use ($lock): ?string {
            foreach (is_array($lock['packages'] ?? null) ? $lock['packages'] : [] as $locked) {
                if (is_array($locked) && ($locked['name'] ?? null) === $package) {
                    return is_string($locked['version'] ?? null) ? $locked['version'] : null;
                }
            }

            return null;
        });
    }
}
