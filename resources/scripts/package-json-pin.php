<?php

// Runs inside a tenant container: php -r '<this>' package.json overrides|resolutions name=range [name=range…]
// Raises a vulnerable package to a fixed range. A direct dependency has its own range raised,
// because npm refuses an override that conflicts with one; anything else gets an npm
// override or a Yarn resolution, which applies however deep the package sits.

[, $file, $field] = $argv;
$contents = (string) file_get_contents($file);
// Objects, not arrays, so an empty {} in the file stays an object when written back.
$json = json_decode($contents);
if (! $json instanceof stdClass) {
    fwrite(STDERR, "{$file} is not valid JSON\n");
    exit(1);
}

foreach (array_slice($argv, 3) as $pin) {
    [$name, $range] = explode('=', $pin, 2);
    $direct = false;
    foreach (['dependencies', 'devDependencies', 'optionalDependencies'] as $section) {
        if (isset($json->{$section}->{$name})) {
            $json->{$section}->{$name} = $range;
            $direct = true;
        }
    }
    if (! $direct) {
        if (! ($json->{$field} ?? null) instanceof stdClass) {
            $json->{$field} = new stdClass;
        }
        $json->{$field}->{$name} = $range;
    }
}

preg_match('/^\{\R([ \t]+)/', $contents, $indent);
$encoded = json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
$encoded = preg_replace_callback('/^(?: {4})+/m', fn (array $m): string => str_repeat($indent[1] ?? '  ', intdiv(strlen($m[0]), 4)), (string) $encoded);
file_put_contents($file, $encoded . (str_ends_with($contents, "\n") ? "\n" : ''));
