<?php

declare(strict_types=1);

namespace App\Services;

/** Raw Pilot failure messages carry command output and container logs; emails get the gist and the run page keeps the rest. */
class PilotReasonSummarizer
{
    private const int MAX_LENGTH = 300;

    /** @return array{summary: string, trimmed: bool}|null */
    public function summarize(?string $reason): ?array
    {
        $reason = trim((string) $reason);
        if ($reason === '') {
            return null;
        }

        if (preg_match('/^Container \S+ did not create a Drupal document root/', $reason)) {
            return [
                'summary' => "Pilot's preview copy of the site did not start. The container ran, but Drupal's web folder never appeared, so Pilot could not apply or test the update. This usually means the site's build needs attention rather than the security update itself.",
                'trimmed' => true,
            ];
        }

        $summary = trim(preg_split('/\R\s*\R/', $reason, 2)[0] ?? $reason);
        $summary = trim(preg_split('/\s*Recent container logs:/', $summary, 2)[0]);

        // "Step failed: <command output>" keeps the step and drops the output.
        if ((str_contains($summary, "\n") || mb_strlen($summary) > self::MAX_LENGTH)
            && preg_match('/^(?<lead>[^\n:]{8,200}?):\s/', $summary, $matches)) {
            $summary = rtrim($matches['lead'], '.') . '.';
        }

        $summary = trim(preg_split('/\R/', $summary, 2)[0]);
        if (mb_strlen($summary) > self::MAX_LENGTH) {
            $summary = rtrim(mb_substr($summary, 0, self::MAX_LENGTH - 1)) . '…';
        }

        return ['summary' => $summary, 'trimmed' => $summary !== $reason];
    }
}
