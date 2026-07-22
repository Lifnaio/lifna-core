<?php

namespace App\Services;

class DrupalWatchdogLogParser
{
    /**
     * @return array<int, array{id: int, date: string, type: string, severity: string, message: string}>
     */
    public function entries(string $output): array
    {
        $entries = [];
        $current = null;

        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            if (preg_match('/^\s*(\d+)\s+(\d{1,2}\/[A-Za-z]{3}\s+\d{2}:\d{2})\s+(\S+)\s+(\S+)\s+(.*)$/', $line, $matches) === 1) {
                if ($current !== null) {
                    $entries[] = $this->normaliseEntry($current);
                }

                $current = [
                    'id' => (int) $matches[1],
                    'date' => $matches[2],
                    'type' => $matches[3],
                    'severity' => $matches[4],
                    'message_lines' => [$matches[5]],
                ];

                continue;
            }

            if ($current === null) {
                continue;
            }

            if ($this->isTableDecoration($line)) {
                continue;
            }

            $current['message_lines'][] = $line;
        }

        if ($current !== null) {
            $entries[] = $this->normaliseEntry($current);
        }

        return $entries;
    }

    /**
     * @return array<int, array{count: int, type: string, severity: string, message: string, latest_id: int, latest_date: string, first_id: int, first_date: string}>
     */
    public function grouped(string $output): array
    {
        $groups = [];

        foreach ($this->entries($output) as $entry) {
            $key = implode('|', [$entry['type'], $entry['severity'], $entry['message']]);

            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'count' => 0,
                    'type' => $entry['type'],
                    'severity' => $entry['severity'],
                    'message' => $entry['message'],
                    'latest_id' => $entry['id'],
                    'latest_date' => $entry['date'],
                    'first_id' => $entry['id'],
                    'first_date' => $entry['date'],
                ];
            }

            $groups[$key]['count']++;
            $groups[$key]['first_id'] = min($groups[$key]['first_id'], $entry['id']);
            $groups[$key]['first_date'] = $entry['date'];
        }

        usort($groups, fn (array $a, array $b): int => [$b['count'], $b['latest_id']] <=> [$a['count'], $a['latest_id']]);

        return $groups;
    }

    private function isTableDecoration(string $line): bool
    {
        $trimmed = trim($line);

        return $trimmed === ''
            || preg_match('/^-+\s+-+/', $trimmed) === 1
            || str_starts_with($trimmed, 'ID ');
    }

    /**
     * @param  array{id: int, date: string, type: string, severity: string, message_lines: array<int, string>}  $entry
     * @return array{id: int, date: string, type: string, severity: string, message: string}
     */
    private function normaliseEntry(array $entry): array
    {
        $message = implode(' ', array_map(trim(...), $entry['message_lines']));
        $message = preg_replace('/\s+/', ' ', $message) ?: '';

        return [
            'id' => $entry['id'],
            'date' => $entry['date'],
            'type' => $entry['type'],
            'severity' => $entry['severity'],
            'message' => trim($message),
        ];
    }
}
