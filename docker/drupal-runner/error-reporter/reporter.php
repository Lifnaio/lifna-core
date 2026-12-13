<?php

// Lifna error reporter. Loaded from lifna.settings.php when error tracking is
// on for the environment. Drupal catches uncaught exceptions itself and hands
// them to every logger, so the Logger below sees them; true fatals (out of
// memory, parse errors) never reach Drupal, so a shutdown function reports
// those. Only the exception, a stack trace with nearby source lines, the
// request method and path, and a hashed user ID are sent: no cookies,
// headers, bodies, query strings or function arguments.

namespace Lifna\ErrorReporter;

final class Reporter
{
    private const MAX_EVENTS_PER_REQUEST = 5;

    private const MAX_FRAMES = 50;

    private const SOURCE_FRAMES = 25;

    private const SOURCE_RADIUS = 7;

    private const APP_ROOT = '/var/www/html/';

    private static ?array $config = null;

    private static array $events = [];

    private static array $seen = [];

    public static function boot(array $config): void
    {
        if (self::$config !== null || empty($config['endpoint']) || empty($config['key'])) {
            return;
        }

        self::$config = $config;
        register_shutdown_function([self::class, 'shutdown']);
    }

    public static function captureThrowable(\Throwable $exception, ?string $userHash = null): void
    {
        if (self::$config === null || isset(self::$seen[spl_object_id($exception)])) {
            return;
        }
        self::$seen[spl_object_id($exception)] = true;

        if ($exception instanceof \Symfony\Component\HttpKernel\Exception\HttpExceptionInterface && $exception->getStatusCode() < 500) {
            return;
        }

        $trace = $exception->getTrace();
        $frames = [self::frame($exception->getFile(), $exception->getLine(), $trace[0] ?? null)];
        foreach ($trace as $index => $call) {
            if (count($frames) >= self::MAX_FRAMES) {
                break;
            }
            if (! isset($call['file'])) {
                continue;
            }
            $frames[] = self::frame($call['file'], (int) ($call['line'] ?? 0), $trace[$index + 1] ?? null);
        }

        self::queue([
            'type' => get_class($exception),
            'message' => $exception->getMessage(),
            'file' => self::relative($exception->getFile()),
            'line' => $exception->getLine(),
            'frames' => self::withSource($frames),
        ], $userHash);
    }

    public static function shutdown(): void
    {
        $error = error_get_last();
        if (is_array($error) && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
            // PHP appends the trace of an uncaught exception to the message;
            // the frames above already carry it when we have it.
            $message = preg_replace('/\s*Stack trace:.*$/s', '', (string) $error['message']);
            self::queue([
                'type' => 'PHP Fatal error',
                'message' => $message,
                'file' => self::relative((string) $error['file']),
                'line' => (int) $error['line'],
                'frames' => self::withSource([['file' => (string) $error['file'], 'line' => (int) $error['line'], 'function' => null]]),
            ], null);
        }

        foreach (self::$events as $event) {
            self::send($event);
        }
        self::$events = [];
    }

    private static function queue(array $event, ?string $userHash): void
    {
        if (count(self::$events) >= self::MAX_EVENTS_PER_REQUEST) {
            return;
        }

        $event['message'] = mb_substr((string) $event['message'], 0, 4000);
        $event['user_hash'] = $userHash;
        $event['request'] = self::request();
        $event['runtime'] = ['php' => PHP_VERSION, 'drupal' => class_exists('\Drupal', false) ? \Drupal::VERSION : null];
        self::$events[] = $event;
    }

    private static function frame(string $file, int $line, ?array $caller): array
    {
        $function = null;
        if (is_array($caller) && isset($caller['function'])) {
            $function = (isset($caller['class']) ? $caller['class'] . ($caller['type'] ?? '::') : '') . $caller['function'] . '()';
        }

        return ['file' => $file, 'line' => $line, 'function' => $function];
    }

    private static function withSource(array $frames): array
    {
        foreach ($frames as $index => $frame) {
            $context = [];
            if ($index < self::SOURCE_FRAMES && $frame['line'] > 0 && str_starts_with($frame['file'], self::APP_ROOT) && is_readable($frame['file'])) {
                $context = self::source($frame['file'], $frame['line']);
            }
            $frames[$index]['file'] = self::relative($frame['file']);
            $frames[$index]['context'] = $context;
        }

        return $frames;
    }

    private static function source(string $file, int $line): array
    {
        $context = [];
        try {
            $handle = new \SplFileObject($file);
            $first = max(1, $line - self::SOURCE_RADIUS);
            $handle->seek($first - 1);
            for ($number = $first; $number <= $line + self::SOURCE_RADIUS && ! $handle->eof(); $number++) {
                $context[(string) $number] = mb_substr(rtrim((string) $handle->current(), "\r\n"), 0, 240);
                $handle->next();
            }
        } catch (\Throwable) {
            return [];
        }

        return $context;
    }

    private static function relative(string $file): string
    {
        return str_starts_with($file, self::APP_ROOT) ? substr($file, strlen(self::APP_ROOT)) : $file;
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

    private static function send(array $event): void
    {
        if (! function_exists('curl_init')) {
            return;
        }

        $body = json_encode($event, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if (! is_string($body)) {
            return;
        }

        $curl = curl_init((string) self::$config['endpoint']);
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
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

final class Logger implements \Psr\Log\LoggerInterface
{
    use \Psr\Log\LoggerTrait;

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $exception = $context['exception'] ?? null;
        if (! $exception instanceof \Throwable) {
            return;
        }

        Reporter::captureThrowable($exception, $this->userHash());
    }

    private function userHash(): ?string
    {
        try {
            $uid = (int) \Drupal::currentUser()->id();
            if ($uid <= 0) {
                return null;
            }

            return hash('sha256', \Drupal\Core\Site\Settings::getHashSalt() . ':lifna-error-user:' . $uid);
        } catch (\Throwable) {
            return null;
        }
    }
}
