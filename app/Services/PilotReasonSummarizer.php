<?php

declare(strict_types=1);

namespace App\Services;

/** Raw security update failure messages carry command output and container logs; emails get the gist and the run page keeps the rest. */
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
                'summary' => "Lifna's preview copy of the site did not start. The container ran, but Drupal's web folder never appeared, so Lifna could not apply or test the update. This usually means the site's build needs attention rather than the security update itself.",
                'trimmed' => true,
            ];
        }

        $summary = $this->before('/\R\s*\R/', $reason);
        $summary = $this->before('/\s*Recent container logs:/', $summary);

        // "Step failed: <command output>" keeps the step and drops the output.
        if ((str_contains($summary, "\n") || mb_strlen($summary) > self::MAX_LENGTH)
            && preg_match('/^(?<lead>[^\n:]{8,200}?):\s/', $summary, $matches)) {
            $summary = rtrim($matches['lead'], '.') . '.';
        }

        $summary = $this->before('/\R/', $summary);
        if (mb_strlen($summary) > self::MAX_LENGTH) {
            $summary = rtrim(mb_substr($summary, 0, self::MAX_LENGTH - 1)) . '…';
        }

        return ['summary' => $summary, 'trimmed' => $summary !== $reason];
    }

    private function before(string $pattern, string $text): string
    {
        $parts = preg_split($pattern, $text, 2);

        return trim(is_array($parts) ? $parts[0] : $text);
    }
}
