<?php

declare(strict_types=1);

namespace App\Services\Demo;

use App\Models\Environment;

/** Example log output for a demo install, in the formats Drush and nginx write, so the Logs pages show something real to read. */
class DemoLogs
{
    public static function watchdog(Environment $env): string
    {
        if (! $env->hasGoneLive()) {
            return '';
        }

        $entries = [
            [12, 'php', 'Error', 'Error: Call to a member function label() on null in WishlistBlock->build() (line 48 of modules/custom/wishlist/src/WishlistBlock.php)'],
            [16, 'cron', 'Info', 'Cron run completed.'],
            [21, 'php', 'Error', 'Error: Call to a member function label() on null in WishlistBlock->build() (line 48 of modules/custom/wishlist/src/WishlistBlock.php)'],
            [31, 'cron', 'Info', 'Cron run completed.'],
            [44, 'access_denied', 'Warning', '/admin/reports/status'],
            [58, 'content', 'Notice', 'page: updated Opening hours.'],
            [76, 'user', 'Notice', 'Session opened for editor.'],
            [95, 'page_not_found', 'Warning', '/wp-login.php'],
            [140, 'page_not_found', 'Warning', '/wp-login.php'],
        ];
        $lines = [' ID       Date          Type            Severity  Message'];
        foreach ($entries as $i => [$minutesAgo, $type, $severity, $message]) {
            $lines[] = sprintf(' %-8d %s  %-15s %-9s %s', 4120 - $i, now()->subMinutes($minutesAgo)->format('d/M H:i'), $type, $severity, $message);
        }

        return implode("\n", $lines) . "\n";
    }

    /** @param  list<string>  $argv  the tail command the Logs page runs */
    public static function webServer(Environment $env, array $argv): string
    {
        $file = (string) end($argv);
        if (! $env->hasGoneLive() || ! str_ends_with($file, '.log')) {
            return '';
        }

        if (str_ends_with($file, 'error.log')) {
            return implode("\n", array_map(
                fn (int $minutesAgo): string => '[' . now()->subMinutes($minutesAgo)->format('D M d H:i:s.u Y') . '] [php:error] [pid 71] PHP Fatal error:  Uncaught Error: Call to a member function label() on null in /var/www/html/web/modules/custom/wishlist/src/WishlistBlock.php:48',
                [22, 21, 12],
            )) . "\n";
        }

        $paths = ['/', '/shop', '/shop/mugs', '/core/misc/drupal.js', '/about', '/wishlist', '/robots.txt', '/shop/bowls', '/contact', '/wp-login.php'];
        $lines = [];
        foreach (range(39, 0) as $i) {
            $path = $paths[$i % 10];
            $status = match ($path) {
                '/wp-login.php' => 404,
                '/wishlist' => 500,
                default => 200,
            };
            // 192.0.2.0/24 is reserved for documentation, so no real visitor's address appears.
            $lines[] = sprintf('192.0.2.%d - - [%s] "GET %s HTTP/1.1" %d %d "-" "Mozilla/5.0"', 10 + $i % 7, now()->subSeconds($i * 41)->format('d/M/Y:H:i:s O'), $path, $status, 1800 + ($i * 977) % 24000);
        }

        return implode("\n", $lines) . "\n";
    }
}
