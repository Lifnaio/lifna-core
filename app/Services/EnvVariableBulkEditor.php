<?php

namespace App\Services;

use App\Models\Environment;
use App\Models\Site;

class EnvVariableBulkEditor
{
    /** What the editor shows instead of a saved value; a line left like this keeps the value it has. */
    public const string MASK = '••••••••';

    public function __construct(
        private readonly EnvFileParser $parser,
        private readonly EnvVariableOverview $overview,
    ) {}

    /**
     * Work out what saving the pasted text would do, without exposing any value in full.
     *
     * @param  array<string, string>  $current  Values set at this scope (pending ones on staged envs)
     * @param  array<string, string>  $inheritedFrom  Key => where an inherited value comes from
     * @return array{
     *     errors: list<array{line: int, message: string}>,
     *     warnings: list<array{line: int, message: string}>,
     *     added: list<array{key: string, masked: string, note: ?string}>,
     *     changed: list<array{key: string, masked: string, note: ?string}>,
     *     unchanged: list<array{key: string, masked: string, note: ?string}>,
     *     removed: list<array{key: string, masked: string, note: ?string}>,
     *     result: array<string, string>,
     * }
     */
    public function plan(string $text, array $current, bool $replace, array $inheritedFrom = []): array
    {
        $inheritedFrom = array_map(fn (string $from): string => $from === 'project' ? 'site-wide' : $from, $inheritedFrom);
        $parsed = $this->parser->parse($text);
        $plan = [
            'errors' => $parsed['errors'],
            'warnings' => $parsed['warnings'],
            'added' => [],
            'changed' => [],
            'unchanged' => [],
            'removed' => [],
            'result' => $replace ? [] : $current,
        ];

        foreach ($parsed['vars'] as $key => $value) {
            if ($value === self::MASK) {
                if (! array_key_exists($key, $current)) {
                    $plan['errors'][] = ['line' => $this->lineOf($text, $key), 'message' => "{$key} has no saved value yet, so type its value."];

                    continue;
                }
                $value = $current[$key];
            }
            $bucket = match (true) {
                ! array_key_exists($key, $current) => 'added',
                $current[$key] !== $value => 'changed',
                default => 'unchanged',
            };
            $note = $bucket === 'added' && isset($inheritedFrom[$key]) ? 'Overrides ' . $inheritedFrom[$key] : null;
            $plan[$bucket][] = ['key' => $key, 'masked' => $this->overview->mask($value), 'note' => $note];
            $plan['result'][$key] = $value;
        }

        if ($replace) {
            foreach ($current as $key => $value) {
                if (! array_key_exists($key, $parsed['vars'])) {
                    $note = isset($inheritedFrom[$key]) ? 'Falls back to ' . $inheritedFrom[$key] : null;
                    $plan['removed'][] = ['key' => $key, 'masked' => $this->overview->mask($value), 'note' => $note];
                }
            }
        }

        return $plan;
    }

    /**
     * The editor's starting text: every saved key with its value hidden.
     *
     * @param  array<string, string>  $vars
     */
    public function maskedText(array $vars): string
    {
        return implode("\n", array_map(fn (string $key): string => $key . '=' . self::MASK, array_keys($vars)));
    }

    private function lineOf(string $text, string $key): int
    {
        foreach (preg_split('/\R/', $text) ?: [] as $i => $line) {
            if (preg_match('/^\s*(export\s+)?' . preg_quote($key, '/') . '\s*=/', $line) === 1) {
                return $i + 1;
            }
        }

        return 0;
    }

    /** @param  array{added: list<mixed>, changed: list<mixed>, removed: list<mixed>}  $plan */
    public function changeCount(array $plan): int
    {
        return count($plan['added']) + count($plan['changed']) + count($plan['removed']);
    }

    /** @param  array{added: list<mixed>, changed: list<mixed>, removed: list<mixed>}  $plan */
    public function summary(array $plan): string
    {
        $parts = [];
        foreach (['added', 'changed', 'removed'] as $bucket) {
            if ($plan[$bucket] !== []) {
                $parts[] = count($plan[$bucket]) . ' ' . $bucket;
            }
        }

        return implode(', ', $parts);
    }

    /**
     * Key => where the environment would inherit it from, so the preview can say what an override replaces.
     *
     * @return array<string, string>
     */
    public function inheritedSources(Site $site, Environment $env): array
    {
        $from = array_fill_keys(array_keys($site->getEnvVarsDecrypted()), 'project');
        foreach ($env->inheritableAncestors() as $ancestor) {
            foreach (array_keys($ancestor->getEnvVarsDecrypted()) as $key) {
                $from[$key] = $ancestor->label();
            }
        }

        return $from;
    }
}
