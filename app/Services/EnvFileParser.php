<?php

namespace App\Services;

class EnvFileParser
{
    public const KEY_PATTERN = '/^[A-Z][A-Z0-9_]*$/';

    public const MAX_KEY_LENGTH = 100;

    public const MAX_VALUE_LENGTH = 8192;

    /**
     * Parse KEY=value lines the way people paste them from a .env file.
     *
     * @return array{vars: array<string, string>, errors: list<array{line: int, message: string}>, warnings: list<array{line: int, message: string}>}
     */
    public function parse(string $text): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $text) ?: [];
        $vars = [];
        $seenOn = [];
        $errors = [];
        $warnings = [];

        for ($i = 0, $count = count($lines); $i < $count; $i++) {
            $lineNo = $i + 1;
            $line = trim($lines[$i]);
            if ($line === '') {
                continue;
            }
            if (str_starts_with($line, '#')) {
                continue;
            }

            if (preg_match('/^export\s+/', $line)) {
                $line = (string) preg_replace('/^export\s+/', '', $line);
            }

            $eq = strpos($line, '=');
            if ($eq === false) {
                $errors[] = ['line' => $lineNo, 'message' => 'Expected KEY=value.'];

                continue;
            }

            $key = trim(substr($line, 0, $eq));
            $raw = ltrim(substr($line, $eq + 1));

            $quote = $raw[0] ?? '';
            if ($quote === '"' || $quote === "'") {
                // Quoted values may span lines, so private keys and certificates paste cleanly.
                $buffer = substr($raw, 1);
                $startLine = $lineNo;
                $closed = $this->closingQuote($buffer, $quote);
                while ($closed === null && $i + 1 < $count) {
                    $i++;
                    $buffer .= "\n" . $lines[$i];
                    $closed = $this->closingQuote($buffer, $quote);
                }
                if ($closed === null) {
                    $errors[] = ['line' => $startLine, 'message' => "Missing closing {$quote} quote."];

                    continue;
                }
                $value = substr($buffer, 0, $closed);
                if ($quote === '"') {
                    $value = strtr($value, ['\\n' => "\n", '\\r' => "\r", '\\t' => "\t", '\\"' => '"', '\\\\' => '\\']);
                }
                $lineNo = $startLine;
            } else {
                $value = rtrim((string) preg_replace('/\s+#.*$/', '', $raw));
            }

            if ($key === '') {
                $errors[] = ['line' => $lineNo, 'message' => 'Missing a variable name before "=".'];

                continue;
            }
            if (strlen($key) > self::MAX_KEY_LENGTH) {
                $errors[] = ['line' => $lineNo, 'message' => 'Name is longer than ' . self::MAX_KEY_LENGTH . ' characters.'];

                continue;
            }
            if (! preg_match(self::KEY_PATTERN, $key)) {
                $errors[] = ['line' => $lineNo, 'message' => "{$key} must be UPPER_SNAKE_CASE (e.g. STRIPE_SECRET_KEY)."];

                continue;
            }
            if ($value === '') {
                $errors[] = ['line' => $lineNo, 'message' => "{$key} has no value."];

                continue;
            }
            if (strlen($value) > self::MAX_VALUE_LENGTH) {
                $errors[] = ['line' => $lineNo, 'message' => "{$key} is longer than " . self::MAX_VALUE_LENGTH . ' characters.'];

                continue;
            }

            if (isset($seenOn[$key])) {
                $warnings[] = ['line' => $lineNo, 'message' => "{$key} is also set on line {$seenOn[$key]}. This line wins."];
            }
            $seenOn[$key] = $lineNo;
            $vars[$key] = $value;
        }

        return ['vars' => $vars, 'errors' => $errors, 'warnings' => $warnings];
    }

    /**
     * Write variables back out as .env lines that parse() reads back to the same values.
     *
     * @param  array<string, string>  $vars
     */
    public function serialize(array $vars): string
    {
        $lines = [];
        foreach ($vars as $key => $value) {
            $lines[] = preg_match('/^[A-Za-z0-9_.,:\/@+%=\-]+$/', $value)
                ? "{$key}={$value}"
                : $key . '="' . strtr($value, ['\\' => '\\\\', '"' => '\\"', "\n" => '\\n', "\r" => '\\r', "\t" => '\\t']) . '"';
        }

        return implode("\n", $lines);
    }

    private function closingQuote(string $buffer, string $quote): ?int
    {
        $len = strlen($buffer);
        for ($j = 0; $j < $len; $j++) {
            if ($quote === '"' && $buffer[$j] === '\\') {
                $j++;

                continue;
            }
            if ($buffer[$j] === $quote) {
                return $j;
            }
        }

        return null;
    }
}
