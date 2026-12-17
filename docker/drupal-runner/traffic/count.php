<?php

// Counts one UTC day of the traffic log the way Core counts Bunny CDN logs, and prints JSON.
// Core runs it in the environment's container: `php count.php YYYY-MM-DD`.

declare(strict_types=1);

define('LOG_DIR', getenv('LIFNA_TRAFFIC_LOG_DIR') ?: '/var/log/lifna');
// Same window as Bunny's raw logs; older files are removed so the container can't fill up.
const RETENTION_DAYS = 3;

$date = $argv[1] ?? '';
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
    fwrite(STDERR, "usage: count.php YYYY-MM-DD\n");
    exit(2);
}

$oldest = gmdate('Y-m-d', time() - (RETENTION_DAYS - 1) * 86400);
foreach (glob(LOG_DIR . '/traffic-*.log') ?: [] as $file) {
    if (preg_match('/traffic-(\d{4}-\d{2}-\d{2})\.log$/', $file, $m) === 1 && $m[1] < $oldest) {
        @unlink($file);
    }
}

function lifna_is_page(string $path): bool
{
    $path = strtolower($path);
    foreach (['/core/', '/sites/', '/modules/', '/themes/', '/libraries/'] as $prefix) {
        if (str_starts_with($path, $prefix)) {
            return false;
        }
    }

    return preg_match('/\.(?:css|js|mjs|map|json|xml|txt|ico|png|jpe?g|gif|svg|webp|avif|bmp|woff2?|ttf|otf|eot|mp4|webm|mp3|wav|ogg|pdf|zip|gz)$/', $path) !== 1;
}

function lifna_is_bot(string $userAgent): bool
{
    if ($userAgent === '' || $userAgent === '-') {
        return true;
    }

    return preg_match('/bot|crawl|spider|slurp|scrape|curl|wget|python|httpclient|okhttp|go-http|java\/|libwww|headless|lighthouse|pingdom|uptime|monitor|statuscake|facebookexternalhit|preview|feed|validator/i', $userAgent) === 1;
}

$result = ['date' => $date, 'requests' => 0, 'page_views' => 0, 'unique_visitors' => 0, 'bandwidth_bytes' => 0];
$visitors = [];
$file = LOG_DIR . "/traffic-{$date}.log";
$handle = is_readable($file) ? fopen($file, 'r') : false;

while ($handle !== false && ($line = fgets($handle)) !== false) {
    $fields = explode("\t", rtrim($line, "\r\n"));
    if (count($fields) < 8) {
        continue;
    }
    [, $peer, $forwarded, $method, $status, $bytes, $userAgent, $path] = $fields;
    $forwarded = $forwarded === '-' ? '' : $forwarded;

    // The container's own health check.
    if ($forwarded === '' && in_array($peer, ['127.0.0.1', '::1'], true)) {
        continue;
    }

    $result['requests']++;
    $result['bandwidth_bytes'] += max(0, (int) $bytes);

    $status = (int) $status;
    if ($method !== 'GET' || $status < 200 || $status >= 400 || ! lifna_is_page($path) || lifna_is_bot($userAgent)) {
        continue;
    }

    // The router appends the address it saw, so the last entry is the one a client can't forge.
    $hops = array_values(array_filter(array_map('trim', explode(',', $forwarded))));
    $client = $hops === [] ? $peer : $hops[count($hops) - 1];

    $result['page_views']++;
    $visitors[$client . '|' . $userAgent] = true;
}

if ($handle !== false) {
    fclose($handle);
}

$result['unique_visitors'] = count($visitors);
echo json_encode($result), "\n";
