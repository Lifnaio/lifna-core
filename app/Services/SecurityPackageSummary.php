<?php

namespace App\Services;

use App\Models\SecurityFinding;
use Illuminate\Support\Collection;

/**
 * One row per package and installed version. A package often has several advisories that the same update fixes, so
 * listing the package says what to do while listing advisories only says how many there are.
 */
class SecurityPackageSummary
{
    private const array WORDS = ['critical' => 'critical', 'high' => 'high', 'medium' => 'moderate', 'low' => 'low', 'unrated' => 'unrated'];

    /**
     * Most severe package first; inside a package, most severe advisory first.
     *
     * @param  Collection<int, SecurityFinding>  $findings
     * @param  array<int, int|null>  $runs  finding id => the run that fixes it, so a package split across runs gets a row for each
     * @return list<array{package: string, javascript: bool, installed: string|null, fixed: string|null, severity: string, mix: string, findings: Collection<int, SecurityFinding>}>
     */
    public function rows(Collection $findings, array $runs = []): array
    {
        $rows = [];
        $groups = $findings
            ->sortByDesc(fn (SecurityFinding $finding): int => $finding->severityRank())
            ->groupBy(fn (SecurityFinding $finding): string => $finding->ecosystem . '|' . $finding->package . '|' . $finding->installed_version . '|' . ($runs[$finding->id] ?? ''));

        foreach ($groups as $group) {
            $first = $group->first();
            if (! $first instanceof SecurityFinding) {
                continue;
            }
            $rows[] = [
                'package' => (string) $first->package,
                'javascript' => $first->isJavaScript(),
                'installed' => $first->installed_version ?: null,
                'fixed' => $this->fixedVersion($group),
                'severity' => $first->normalisedSeverity(),
                'mix' => $this->mix($group),
                'findings' => $group->values(),
            ];
        }

        return $rows;
    }

    /**
     * "2 critical · 5 high", most severe first.
     *
     * @param  Collection<int, SecurityFinding>  $findings
     */
    public function mix(Collection $findings): string
    {
        $counts = $findings->countBy(fn (SecurityFinding $finding): string => $finding->normalisedSeverity());

        return collect(self::WORDS)
            ->filter(fn (string $word, string $severity): bool => $counts->has($severity))
            ->map(fn (string $word, string $severity): string => $counts->get($severity) . ' ' . $word)
            ->implode(' · ');
    }

    /**
     * The version that clears every advisory in the group, or null while one of them has no fix.
     *
     * @param  Collection<int, SecurityFinding>  $findings
     */
    private function fixedVersion(Collection $findings): ?string
    {
        $versions = $findings->map(fn (SecurityFinding $finding): string => (string) $finding->fixed_version);
        if ($versions->contains('')) {
            return null;
        }

        $highest = $versions->reduce(fn (?string $highest, string $version): string => $highest === null || version_compare(ltrim($version, 'v'), ltrim($highest, 'v'), '>') ? $version : $highest);

        return is_string($highest) ? $highest : null;
    }
}
