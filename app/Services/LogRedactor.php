<?php

namespace App\Services;

/**
 * Centralised secret redaction for any user-visible log output.
 * Used by the shell broker's bash-history dump and user-visible action logs.
 *
 * Patterns are added in order of confidence — the first match wins per substring.
 * Replacements use a [REDACTED:type] tag so audit reviewers know what was scrubbed
 * without exposing the value.
 */
class LogRedactor
{
    /**
     * @var list<array{name: string, pattern: string}>
     */
    private readonly array $patterns;

    public function __construct(?array $patterns = null)
    {
        // Named-prefix patterns first (highest confidence), then env-style assignments,
        // then generic high-entropy fallback so we don't leak unknown token formats.
        $this->patterns = $patterns ?? self::defaultPatterns();
    }

    /**
     * Web server logs are mostly long URL paths and user agents, which the high-entropy
     * fallback would blank out, so it is swapped for rules aimed at secrets that travel in URLs.
     */
    public static function forWebServerLogs(): self
    {
        $patterns = array_values(array_filter(self::defaultPatterns(), fn (array $rule): bool => $rule['name'] !== 'high_entropy'));
        $patterns[] = ['name' => 'url_secret', 'pattern' => '/([?&](?:token|access_token|api_key|apikey|key|password|pass|secret|signature|sig|hash|code)=)([^&\s"]+)/i'];
        $patterns[] = ['name' => 'one_time_login', 'pattern' => '#(/user/reset/\d+/\d+/)([A-Za-z0-9_-]+)#'];

        return new self($patterns);
    }

    /** @return list<array{name: string, pattern: string}> */
    private static function defaultPatterns(): array
    {
        return [
            ['name' => 'stripe_secret', 'pattern' => '/\bsk_(?:live|test)_[A-Za-z0-9]{16,}\b/'],
            ['name' => 'stripe_restricted', 'pattern' => '/\brk_(?:live|test)_[A-Za-z0-9]{16,}\b/'],
            ['name' => 'stripe_webhook', 'pattern' => '/\bwhsec_[A-Za-z0-9+\/=]{16,}/'],
            ['name' => 'stripe_publishable', 'pattern' => '/\bpk_(?:live|test)_[A-Za-z0-9]{16,}\b/'],
            ['name' => 'github_pat', 'pattern' => '/\bghp_[A-Za-z0-9]{30,}\b/'],
            ['name' => 'github_fine_grained', 'pattern' => '/\bgithub_pat_\w{30,}\b/'],
            ['name' => 'url_password', 'pattern' => '#(\b[a-z][a-z0-9+.-]*://[^\s/:@\[]*:)([^\s/@\[]+)(?=@)#i'],
            ['name' => 'github_oauth', 'pattern' => '/\bgho_[A-Za-z0-9]{30,}\b/'],
            ['name' => 'github_app', 'pattern' => '/\bghs_[A-Za-z0-9]{30,}\b/'],
            ['name' => 'aws_access_key', 'pattern' => '/\bAKIA[0-9A-Z]{16}\b/'],
            ['name' => 'slack_bot', 'pattern' => '/\bxox[abprs]-[A-Za-z0-9-]{10,}\b/'],
            ['name' => 'jwt', 'pattern' => '/\beyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,}\b/'],
            // FOO_TOKEN=bar / --password=bar / "secret":"bar"
            ['name' => 'inline_password', 'pattern' => '/(--?(?:password|pass|pw|secret|token|api[_-]?key)[\s=:]+)([^\s"\']+)/i'],
            // First capture includes the '=' so the redaction preserves it for readability:
            // DB_PASSWORD=hunter2 → DB_PASSWORD=[REDACTED:env_assignment_secret]
            ['name' => 'env_assignment_secret', 'pattern' => '/\b([A-Z][A-Z0-9_]*(?:PASSWORD|SECRET|TOKEN|KEY|API_KEY)=)([^\s]+)/'],
            // Generic fallback: 32+ char hex/base64-ish blobs that look like opaque keys.
            // Bias to over-redact in logs (we can prove no secret leaked) per Chris's instruction.
            ['name' => 'high_entropy', 'pattern' => '/\b[A-Za-z0-9+\/=_-]{40,}\b/'],
        ];
    }

    public function redact(string $input): string
    {
        $out = $input;
        foreach ($this->patterns as $rule) {
            // Patterns with a captured prefix (inline_password, env_assignment_secret)
            // preserve the key/flag and only blank the value, so reviewers know WHICH
            // setting was being changed without seeing the secret itself.
            if (str_contains((string) $rule['pattern'], '(') && ! str_starts_with((string) $rule['pattern'], '/(?')) {
                $out = preg_replace_callback($rule['pattern'], function (array $m) use ($rule): string {
                    if (count($m) >= 3) {
                        return $m[1] . '[REDACTED:' . $rule['name'] . ']';
                    }

                    return '[REDACTED:' . $rule['name'] . ']';
                }, (string) $out);
            } else {
                $out = preg_replace($rule['pattern'], '[REDACTED:' . $rule['name'] . ']', (string) $out);
            }
        }

        return $out;
    }
}
