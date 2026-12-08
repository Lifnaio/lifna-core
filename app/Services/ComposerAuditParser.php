<?php

declare(strict_types=1);

namespace App\Services;

use InvalidArgumentException;

class ComposerAuditParser
{
    private const int MAX_TEXT = 10000;

    /**
     * @param  array<string, mixed>|string  $input
     * @return list<array{package: string, advisory_id: string, title: string|null, affected_versions: string|null, cve: string|null, severity: string|null, advisory_url: string|null, installed_version: string}>
     */
    public function parse(string|array $input): array
    {
        $data = is_array($input) ? $input : json_decode($input, true);
        if (! is_array($data)) {
            throw new InvalidArgumentException('Composer audit did not return valid JSON.');
        }

        $findings = [];
        $advisoriesByPackage = is_array($data['advisories'] ?? null) ? $data['advisories'] : [];
        foreach ($advisoriesByPackage as $package => $advisories) {
            if (! is_array($advisories)) {
                continue;
            }

            foreach ($advisories as $key => $advisory) {
                if (! is_array($advisory)) {
                    continue;
                }

                $rawId = $advisory['advisoryId'] ?? $advisory['advisory_id'] ?? $key;
                $id = is_scalar($rawId) ? (string) $rawId : 'unknown-advisory';
                $sources = is_array($advisory['sources'] ?? null) ? $advisory['sources'] : [];
                $cveSource = null;
                foreach ($sources as $source) {
                    if (is_array($source) && ($source['name'] ?? null) === 'CVE') {
                        $cveSource = $source;
                        break;
                    }
                }

                $title = $advisory['title'] ?? null;
                $affectedVersions = $advisory['affectedVersions'] ?? $advisory['affected_versions'] ?? null;
                $cve = $advisory['cve'] ?? (is_array($cveSource) ? ($cveSource['remoteId'] ?? null) : null);
                $severity = $advisory['severity'] ?? null;
                $link = $advisory['link'] ?? null;
                $installedVersion = $advisory['version'] ?? $advisory['installedVersion'] ?? $advisory['installed_version'] ?? '';

                $findings[] = [
                    'package' => (string) $package,
                    'advisory_id' => $id,
                    'title' => is_scalar($title) ? mb_substr((string) $title, 0, self::MAX_TEXT) : null,
                    'affected_versions' => is_scalar($affectedVersions) ? mb_substr((string) $affectedVersions, 0, self::MAX_TEXT) : null,
                    'cve' => is_scalar($cve) ? (string) $cve : null,
                    'severity' => is_scalar($severity) ? (string) $severity : null,
                    'advisory_url' => is_scalar($link) ? (string) $link : null,
                    'installed_version' => is_scalar($installedVersion) ? (string) $installedVersion : '',
                ];
            }
        }

        return $findings;
    }
}
