<?php

// Runs inside a tenant container: php -r '<this>' yarn.lock package [package…]
// Drops the named packages' entries from a Yarn 1 lockfile so the next `yarn install`
// re-resolves them to the newest versions their ranges allow. Yarn 1 has no command for that.

[, $file] = $argv;
$packages = array_slice($argv, 2);
$kept = [];
$skipping = false;
foreach (preg_split('/(?<=\n)/', (string) file_get_contents($file)) ?: [] as $line) {
    if (trim($line) === '') {
        if ($skipping) {
            $skipping = false;

            continue;
        }
    } elseif ($line[0] !== ' ' && $line[0] !== '#') {
        $first = trim(explode(',', rtrim(trim($line), ':'))[0], "\" '");
        $at = strpos($first, '@', 1);
        $skipping = in_array($at === false ? $first : substr($first, 0, $at), $packages, true);
    }
    if (! $skipping) {
        $kept[] = $line;
    }
}
file_put_contents($file, implode('', $kept));
