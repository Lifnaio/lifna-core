<?php

declare(strict_types=1);

namespace App\Services;

class JavaScriptLockfileParser
{
    // Workspace, file: and git dependencies have no registry version to audit.
    private const string VERSION_PATTERN = '/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?(?:\+[0-9A-Za-z.-]+)?$/';

    /** @return array<string, list<string>> package name => installed versions */
    public function packages(string $path, string $contents): array
    {
        $packages = str_ends_with($path, 'yarn.lock') ? $this->yarn($contents) : $this->npm($contents);
        ksort($packages);

        return array_map(fn (array $versions): array => array_values(array_unique($versions)), $packages);
    }

    /** @return array<string, list<string>> */
    private function npm(string $contents): array
    {
        $lock = json_decode($contents, true);
        if (! is_array($lock)) {
            return [];
        }

        $packages = [];
        if (is_array($lock['packages'] ?? null)) {
            foreach ($lock['packages'] as $key => $entry) {
                $key = (string) $key;
                $position = strrpos($key, 'node_modules/');
                if ($position === false) {
                    continue;
                }
                if (! is_array($entry)) {
                    continue;
                }
                if (($entry['link'] ?? false) === true) {
                    continue;
                }
                $name = is_string($entry['name'] ?? null) ? $entry['name'] : substr($key, $position + strlen('node_modules/'));
                $this->add($packages, $name, $entry['version'] ?? null);
            }

            return $packages;
        }

        $walk = function (array $dependencies) use (&$walk, &$packages): void {
            foreach ($dependencies as $name => $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $this->add($packages, (string) $name, $entry['version'] ?? null);
                if (is_array($entry['dependencies'] ?? null)) {
                    $walk($entry['dependencies']);
                }
            }
        };
        $walk(is_array($lock['dependencies'] ?? null) ? $lock['dependencies'] : []);

        return $packages;
    }

    /**
     * Handles both Yarn 1 (`version "1.2.3"`) and Yarn 2+ (`version: 1.2.3`) entries.
     *
     * @return array<string, list<string>>
     */
    private function yarn(string $contents): array
    {
        $packages = [];
        $name = null;
        foreach (preg_split('/\R/', $contents) ?: [] as $line) {
            if ($line === '') {
                continue;
            }
            if (str_starts_with($line, '#')) {
                continue;
            }
            if (! str_starts_with($line, ' ')) {
                $name = str_ends_with($line, ':') ? $this->yarnName(rtrim($line, ':')) : null;

                continue;
            }
            if ($name !== null && preg_match('/^\s{2}version:?\s+"?([^"\s]+)"?\s*$/', $line, $matches)) {
                $this->add($packages, $name, $matches[1]);
                $name = null;
            }
        }

        return $packages;
    }

    private function yarnName(string $header): ?string
    {
        $first = trim(explode(',', $header)[0], " \"'");
        $at = strpos($first, '@', 1);
        if ($first === '__metadata' || $at === false) {
            return null;
        }

        return substr($first, 0, $at);
    }

    /** @param array<string, list<string>> $packages */
    private function add(array &$packages, string $name, mixed $version): void
    {
        if ($name !== '' && is_string($version) && preg_match(self::VERSION_PATTERN, $version)) {
            $packages[$name][] = $version;
        }
    }
}
