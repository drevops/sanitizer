<?php

/**
 * @file
 * Entry point of the benchmark.
 */

declare(strict_types=1);

use DrevOps\Sanitizer\Tests\Benchmark\CompareCommand;
use DrevOps\Sanitizer\Tests\Benchmark\ExportCommand;
use DrevOps\Sanitizer\Tests\Benchmark\FillCommand;
use DrevOps\Sanitizer\Tests\Benchmark\MeasureCommand;
use DrevOps\Sanitizer\Tests\Benchmark\PrepareCommand;
use Symfony\Component\Console\Application;

require_once __DIR__ . '/../../vendor/autoload.php';

$application = new Application('Sanitizer benchmark');
$application->addCommands([new CompareCommand(), new ExportCommand(), new FillCommand(), new MeasureCommand(), new PrepareCommand()]);
$application->run();
