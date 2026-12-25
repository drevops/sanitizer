<?php

/**
 * @file
 * Merges the coverage of all test runs and checks the total.
 *
 * Usage: php tests/coverage/merge.php [lowest percentage of covered lines]
 *
 * Reads "*.cov" files of PHPUnit and "process-*.json" files of "prepend.php"
 * from ".logs/coverage" and its subdirectories. Writes the reports to ".logs".
 */

declare(strict_types=1);

use SebastianBergmann\CodeCoverage\CodeCoverage;
use SebastianBergmann\CodeCoverage\Data\RawCodeCoverageData;
use SebastianBergmann\CodeCoverage\Driver\Selector;
use SebastianBergmann\CodeCoverage\Filter;
use SebastianBergmann\CodeCoverage\Report\Cobertura;
use SebastianBergmann\CodeCoverage\Report\Html\Facade;
use SebastianBergmann\CodeCoverage\Report\Text;
use SebastianBergmann\CodeCoverage\Report\Thresholds;
use Symfony\Component\Finder\Finder;

$root = dirname(__DIR__, 2);
require_once $root . '/vendor/autoload.php';

$logs = $root . '/.logs';
$threshold = (float) ($argv[1] ?? 0);

$filter = new Filter();
$filter->includeFiles(array_keys(iterator_to_array((new Finder())->files()->in($root . '/src')->name('*.php'))));
$coverage = new CodeCoverage((new Selector())->forLineCoverage($filter), $filter);
$coverage->ignoreDeprecatedCode();

$reports = (new Finder())->files()->in($logs . '/coverage')->name('*.cov')->sortByName();
$processes = (new Finder())->files()->in($logs . '/coverage')->name('process-*.json');

// Without one of them, the total would be low for no visible reason.
if (count($reports) === 0 || count($processes) === 0) {
  fwrite(STDERR, sprintf("Expected coverage of PHPUnit and of separate processes in \"%s/coverage\", found %d and %d files.\n", $logs, count($reports), count($processes)));
  exit(1);
}

$lines = [];

foreach ($processes as $process) {
  foreach (json_decode($process->getContents(), TRUE, 512, JSON_THROW_ON_ERROR) as $file => $counts) {
    foreach ($counts as $line => $count) {
      $lines[$file][$line] = max($lines[$file][$line] ?? $count, $count);
    }
  }
}

$coverage->append(RawCodeCoverageData::fromXdebugWithoutPathCoverage($lines), 'separate processes');

foreach ($reports as $report) {
  $coverage->merge(require $report->getPathname());
}

$text = (new Text(Thresholds::default(), TRUE))->process($coverage);
file_put_contents($logs . '/coverage.txt', $text);
(new Cobertura())->process($coverage, $logs . '/cobertura.xml');
(new Facade())->process($coverage, $logs . '/.coverage-html');

$total = $coverage->getReport();
$percentage = 100 * $total->numberOfExecutedLines() / $total->numberOfExecutableLines();

echo $text;
printf("Merged %d PHPUnit reports and %d separate processes.\nCoverage: %.2f%% (threshold: %.2f%%)\n", count($reports), count($processes), $percentage, $threshold);

if ($percentage < $threshold) {
  fwrite(STDERR, "FAIL: coverage too low\n");
  exit(1);
}
