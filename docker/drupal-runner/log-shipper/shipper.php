<?php

// Lifna log shipper. Loaded from lifna.settings.php when the site has a log
// shipping integration. Drupal hands every log entry to every logger; this
// one keeps those at or above the configured severity and posts them in one
// newline-delimited JSON request when PHP shuts down. The request path is
// sent without its query string, and the client IP and referer are left out,
// because query strings and IPs often carry personal data.

namespace Lifna\LogShipper;

final class Shipper
{
    private const MAX_ENTRIES_PER_REQUEST = 100;

    private const MAX_MESSAGE_BYTES = 32000;

    private const LEVELS = ['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug'];

    private static ?array $config = null;

    private static array $lines = [];

    public static function boot(array $config): void
    {
        if (self::$config !== null || empty($config['endpoint'])) {
            return;
        }

        self::$config = $config + ['min_severity' => 4, 'fields' => []];
        register_shutdown_function([self::class, 'flush']);
    }

    public static function record(int $severity, string $message, array $context): void
    {
        if (self::$config === null || $severity > (int) self::$config['min_severity'] || count(self::$lines) >= self::MAX_ENTRIES_PER_REQUEST) {
            return;
        }

        $entry = [
            '@timestamp' => gmdate('Y-m-d\TH:i:s\Z', (int) ($context['timestamp'] ?? time())),
            'message' => mb_substr(self::interpolate($message, $context), 0, self::MAX_MESSAGE_BYTES),
            'level' => self::LEVELS[$severity] ?? 'info',
            'severity' => $severity,
            'channel' => (string) ($context['channel'] ?? 'php'),
            'uid' => isset($context['uid']) ? (int) $context['uid'] : null,
        ] + self::request() + self::$config['fields'];

        $exception = $context['exception'] ?? null;
        if ($exception instanceof \Throwable) {
            $entry['exception_class'] = get_class($exception);
            $entry['exception_file'] = $exception->getFile() . ':' . $exception->getLine();
        }

        $line = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if (is_string($line)) {
            self::$lines[] = $line;
        }
    }

    public static function flush(): void
    {
        if (self::$lines === [] || ! function_exists('curl_init')) {
            return;
        }

        $body = implode("\n", self::$lines);
        self::$lines = [];

        $curl = curl_init((string) self::$config['endpoint']);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT_MS => 1000,
            CURLOPT_TIMEOUT_MS => 2000,
            CURLOPT_NOSIGNAL => true,
        ]);
        curl_exec($curl);
        curl_close($curl);
    }

    private static function interpolate(string $message, array $context): string
    {
        $replacements = [];
        foreach ($context as $key => $value) {
            if (is_string($key) && $key !== '' && in_array($key[0], ['@', '%', ':'], true) && (is_scalar($value) || $value instanceof \Stringable)) {
                $replacements[$key] = strip_tags((string) $value);
            }
        }

        return strip_tags(strtr($message, $replacements));
    }

    private static function request(): array
    {
        if (PHP_SAPI === 'cli') {
            return ['method' => 'CLI', 'path' => null];
        }

        $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);

        return [
            'method' => substr((string) ($_SERVER['REQUEST_METHOD'] ?? ''), 0, 16) ?: null,
            'path' => is_string($path) ? mb_substr($path, 0, 1024) : null,
        ];
    }
}

final class Logger implements \Psr\Log\LoggerInterface
{
    use \Psr\Log\LoggerTrait;

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        // Drupal passes RfcLogLevel integers; other callers may pass PSR-3 names.
        $named = array_search((string) $level, ['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug'], true);
        $severity = is_int($level) ? $level : ($named === false ? 6 : $named);
        Shipper::record($severity, (string) $message, $context);
    }
}
