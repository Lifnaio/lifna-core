<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class JavaScriptAuditService
{
    private const int PACKAGES_PER_REQUEST = 400;

    private const array SEVERITY_RANK = ['critical' => 4, 'high' => 3, 'moderate' => 2, 'medium' => 2, 'low' => 1];

    public function __construct(private readonly JavaScriptLockfileParser $parser) {}

    /**
     * Asks the npm registry's bulk advisory endpoint (the one `npm audit` uses) about every
     * package in the lockfiles. Yarn lockfiles are covered too, since only names and versions are sent.
     *
     * @param  array<string, string>  $lockfiles  path => contents
     * @return array{lockfiles: list<string>, packages: int, advisories: list<array{package: string, version: string, advisory_id: string, title: string, severity: string, vulnerable_versions: string, url: string|null, lockfiles: list<string>}>}
     */
    public function audit(array $lockfiles): array
    {
        $versions = [];
        $foundIn = [];
        foreach ($lockfiles as $path => $contents) {
            foreach ($this->parser->packages($path, $contents) as $name => $packageVersions) {
                foreach ($packageVersions as $version) {
                    $versions[$name][$version] = true;
                    $foundIn[$name][$version][$path] = true;
                }
            }
        }

        $advisories = [];
        foreach (array_chunk(array_keys($versions), self::PACKAGES_PER_REQUEST) as $names) {
            $payload = [];
            foreach ($names as $name) {
                $payload[$name] = array_keys($versions[$name]);
            }
            foreach ($this->lookup($payload) as $name => $packageAdvisories) {
                foreach (is_array($packageAdvisories) ? $packageAdvisories : [] as $advisory) {
                    if (! is_array($advisory)) {
                        continue;
                    }
                    if (! isset($versions[$name])) {
                        continue;
                    }
                    $range = is_string($advisory['vulnerable_versions'] ?? null) ? $advisory['vulnerable_versions'] : '*';
                    foreach (array_keys($versions[$name]) as $version) {
                        if (! $this->satisfies((string) $version, $range)) {
                            continue;
                        }
                        $advisories[] = [
                            'package' => (string) $name,
                            'version' => (string) $version,
                            'advisory_id' => is_scalar($advisory['id'] ?? null) ? (string) $advisory['id'] : '',
                            'title' => is_string($advisory['title'] ?? null) ? mb_substr($advisory['title'], 0, 500) : 'Security advisory',
                            'severity' => $this->severity($advisory['severity'] ?? null),
                            'vulnerable_versions' => $range,
                            'url' => is_string($advisory['url'] ?? null) ? $advisory['url'] : null,
                            'lockfiles' => array_keys($foundIn[$name][$version]),
                        ];
                    }
                }
            }
        }

        usort($advisories, fn (array $a, array $b): int => [self::SEVERITY_RANK[$b['severity']] ?? 0, $a['package']] <=> [self::SEVERITY_RANK[$a['severity']] ?? 0, $b['package']]);

        return ['lockfiles' => array_keys($lockfiles), 'packages' => count($versions), 'advisories' => $advisories];
    }

    /**
     * npm advisory ranges are comparator sets (`>=1.0.0 <1.2.5`) joined by `||`. A range this
     * does not understand counts as a match: a false alarm beats a missed advisory.
     */
    public function satisfies(string $version, string $range): bool
    {
        foreach (explode('||', $range) as $set) {
            $set = trim(preg_replace('/([<>]=?|=)\s+/', '$1', $set) ?? $set);
            if ($set === '' || $set === '*') {
                return true;
            }
            $matches = true;
            foreach (preg_split('/\s+/', $set) ?: [] as $comparator) {
                if (! preg_match('/^(<=|>=|<|>|=)?v?(\d+(?:\.\d+){0,2}(?:-[0-9A-Za-z.-]+)?)$/', $comparator, $parts)) {
                    return true;
                }
                $operator = $parts[1] === '' || $parts[1] === '=' ? '==' : $parts[1];
                if (! version_compare($this->normalise($version), $this->normalise($parts[2]), $operator)) {
                    $matches = false;
                    break;
                }
            }
            if ($matches) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, list<string>>  $payload
     * @return array<string, mixed>
     */
    private function lookup(array $payload): array
    {
        $response = Http::timeout(30)->acceptJson()->post(config()->string('lifna.dependency_checks.npm_audit_url'), $payload);
        $body = $response->json();
        if (! $response->successful() || ! is_array($body)) {
            throw new RuntimeException('The npm advisory database did not answer (HTTP ' . $response->status() . ').');
        }

        $advisories = [];
        foreach ($body as $name => $list) {
            $advisories[(string) $name] = $list;
        }

        return $advisories;
    }

    private function severity(mixed $severity): string
    {
        $severity = is_string($severity) ? strtolower($severity) : '';

        return match ($severity) {
            'critical', 'high', 'low' => $severity,
            'moderate', 'medium' => 'medium',
            default => 'unrated',
        };
    }

    // version_compare ranks "1.2.3-beta" above "1.2.3"; a dot before the tag puts it below, as semver does.
    private function normalise(string $version): string
    {
        $parts = explode('-', $version, 2);
        $core = implode('.', array_pad(explode('.', $parts[0]), 3, '0'));

        return isset($parts[1]) ? $core . '.dev-' . $parts[1] : $core;
    }
}
