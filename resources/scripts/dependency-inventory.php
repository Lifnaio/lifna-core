<?php

// Runs inside a tenant container with `php -r`, so it stands alone: no Lifna classes, no autoloader.
// Lockfiles leave gzipped because a Pod returns a limited amount of stdout per command.

$out = ['php' => PHP_VERSION, 'drupal' => null, 'node' => null, 'database' => null, 'lockfiles' => []];

foreach (['web/core/lib/Drupal.php', 'docroot/core/lib/Drupal.php', 'core/lib/Drupal.php'] as $file) {
    if (is_file($file) && preg_match("/const VERSION = '([^']+)'/", (string) file_get_contents($file), $m)) {
        $out['drupal'] = $m[1];
        break;
    }
}

if (preg_match('/^v?(\d+\.\d+\.\d+)/', trim((string) @shell_exec('node --version 2>/dev/null')), $m)) {
    $out['node'] = $m[1];
}

$db = trim((string) @shell_exec('timeout 20 drush sql:query "SELECT VERSION()" 2>/dev/null'));
if ($db !== '') {
    $out['database'] = trim((string) strtok($db, "\n"));
}

$names = ['package-lock.json', 'npm-shrinkwrap.json', 'yarn.lock'];
$lockfiles = [];
$add = static function (string $path) use (&$lockfiles): void {
    if (is_file($path) && filesize($path) <= 20 * 1024 * 1024) {
        $lockfiles[$path] = (string) file_get_contents($path);
    }
};
foreach ($names as $name) {
    $add($name);
}
foreach (['web', 'docroot', ''] as $docroot) {
    foreach (['themes/custom', 'modules/custom', 'profiles/custom'] as $dir) {
        $base = ltrim($docroot . '/' . $dir, '/');
        if (! is_dir($base)) {
            continue;
        }
        $iterator = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($base, FilesystemIterator::SKIP_DOTS),
            static fn (SplFileInfo $f): bool => ! ($f->isDir() && in_array($f->getFilename(), ['node_modules', 'vendor', '.git'], true)),
        ));
        $iterator->setMaxDepth(5);
        foreach ($iterator as $file) {
            if (in_array($file->getFilename(), $names, true)) {
                $add($file->getPathname());
            }
        }
    }
}
ksort($lockfiles);
$out['lockfiles'] = base64_encode((string) gzencode((string) json_encode($lockfiles), 6));

echo json_encode($out);
