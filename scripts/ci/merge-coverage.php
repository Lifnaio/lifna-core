<?php

declare(strict_types=1);

// Joins the coverage each part of the suite wrote and fails below a minimum: merge-coverage.php <directory> <minimum %>.

use SebastianBergmann\CodeCoverage\CodeCoverage;
use SebastianBergmann\CodeCoverage\Report\Clover;
use SebastianBergmann\CodeCoverage\Report\Text;
use SebastianBergmann\CodeCoverage\Report\Thresholds;

require __DIR__ . '/../../vendor/autoload.php';

[, $directory, $minimum] = $argv;

$merged = null;
foreach (glob($directory . '/*.cov') ?: [] as $file) {
    $part = require $file;
    if (! $part instanceof CodeCoverage) {
        fwrite(STDERR, "{$file} is not a coverage file.\n");
        exit(1);
    }
    if ($merged instanceof CodeCoverage) {
        $merged->merge($part);
    } else {
        $merged = $part;
    }
}

if (! $merged instanceof CodeCoverage) {
    fwrite(STDERR, "No coverage files in {$directory}.\n");
    exit(1);
}

(new Clover)->process($merged, $directory . '/clover.xml');
$summary = (new Text(Thresholds::default(), showOnlySummary: true))->process($merged);
file_put_contents($directory . '/coverage.txt', $summary);
echo $summary;

$percentage = $merged->getReport()->percentageOfExecutedLines()->asFloat();
if ($percentage < (float) $minimum) {
    fwrite(STDERR, sprintf("Line coverage is %.1f%%, below the minimum of %s%%.\n", $percentage, $minimum));
    exit(1);
}
