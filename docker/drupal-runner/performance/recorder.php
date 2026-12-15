<?php

// Lifna performance recorder. Loaded from lifna.settings.php. Each web request
// appends one line (duration, peak memory, status, method and path without the
// query string) to a spool file when PHP shuts down. About once a minute the
// request that finds the spool old enough renames it, which is atomic, so only
// one request ships each batch to Lifna; the rest only pay for one append.

namespace Lifna\Performance;

final class Recorder
{
    private const SPOOL = '/tmp/lifna-performance.ndjson';

    private const STAMP = '/tmp/lifna-performance.started';

    private const FLUSH_AFTER_SECONDS = 60;

    private const MAX_BATCH_BYTES = 1048576;

    private static ?array $config = null;

    public static function boot(array $config): void
    {
        if (self::$config !== null || PHP_SAPI === 'cli' || empty($config['endpoint']) || empty($config['key'])) {
            return;
        }

        self::$config = $config;
        register_shutdown_function([self::class, 'shutdown']);
    }

    public static function shutdown(): void
    {
        $started = (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true));
        $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
        $line = json_encode([
            't' => (int) $started,
            'ms' => (int) round((microtime(true) - $started) * 1000),
            'mem' => (int) round(memory_get_peak_usage(true) / 1024),
            'status' => (int) (http_response_code() ?: 200),
            'method' => substr((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), 0, 8),
            'path' => is_string($path) ? mb_substr($path, 0, 512) : '/',
        ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        if (! is_string($line) || @file_put_contents(self::SPOOL, $line . "\n", FILE_APPEND | LOCK_EX) === false) {
            return;
        }

        $stamp = @filemtime(self::STAMP);
        if ($stamp === false) {
            @touch(self::STAMP);

            return;
        }
        if (time() - $stamp < self::FLUSH_AFTER_SECONDS) {
            return;
        }

        $claimed = self::SPOOL . '.' . getmypid() . '.sending';
        if (! @rename(self::SPOOL, $claimed)) {
            return;
        }
        @touch(self::STAMP);

        $body = @file_get_contents($claimed, false, null, 0, self::MAX_BATCH_BYTES);
        @unlink($claimed);
        if (is_string($body) && $body !== '') {
            self::send(substr($body, 0, (int) strrpos($body, "\n")));
        }
    }

    private static function send(string $body): void
    {
        if ($body === '' || ! function_exists('curl_init')) {
            return;
        }

        $curl = curl_init((string) self::$config['endpoint']);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/x-ndjson',
                'Accept: application/json',
                'Authorization: Bearer ' . self::$config['key'],
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT_MS => 500,
            CURLOPT_TIMEOUT_MS => 1500,
            CURLOPT_NOSIGNAL => true,
        ]);
        curl_exec($curl);
        curl_close($curl);
    }
}
