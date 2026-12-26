<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Benchmark;

use AlexSkrypnyk\File\File;
use PhpBench\Attributes\AfterMethods;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\Groups;
use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\ParamProviders;
use PhpBench\Attributes\Revs;
use PhpBench\Attributes\Timeout;

// The autoloader belongs to the measured revision, which may lack this trait.
require_once __DIR__ . '/ApplicationTrait.php';

/**
 * Measures the files commands on the files that "prepare" creates.
 *
 * The application is the one that the PHPBench bootstrap file loads, which can
 * be another revision. This class therefore uses only its command line, and no
 * other class of the benchmark.
 */
#[BeforeMethods('setUp')]
#[AfterMethods('tearDown')]
#[Groups(['files'])]
#[Iterations(1)]
#[ParamProviders('provideFiles')]
#[Revs(1)]
#[Timeout(600)]
class FilesBench {

  use ApplicationTrait;

  /**
   * How many files each source directory has.
   */
  public const array COUNTS = [1000, 5000, 10000];

  /**
   * Prepare an empty place for the copy.
   */
  public function setUp(): void {
    // PHPBench turns this off, but the app runs with it.
    gc_enable();

    $this->tearDown();
  }

  /**
   * Remove the copy and the generated dummies.
   */
  public function tearDown(): void {
    File::remove(static::getDirectory() . '/copy');
    File::remove(static::getDirectory() . '/cache');
  }

  /**
   * Get the directory that has the source directories.
   */
  public static function getDirectory(): string {
    return getenv('SANITIZER_BENCHMARK_DIR') ?: dirname(__DIR__, 2) . '/.logs/benchmark-files';
  }

  /**
   * Provide each source directory.
   *
   * @return \Iterator<string, array{source: string}>
   *   The parameters.
   */
  public function provideFiles(): \Iterator {
    foreach (static::COUNTS as $count) {
      yield number_format($count) . ' files' => ['source' => static::getDirectory() . '/' . $count];
    }
  }

  /**
   * Measure a copy without Sanitizer.
   *
   * @param array{source: string} $parameters
   *   The parameters.
   */
  #[Groups(['reference'])]
  public function benchCopyWithCp(array $parameters): void {
    $this->runProgram(['cp', '-R', $parameters['source'], static::getDirectory() . '/copy']);
  }

  /**
   * Measure an export that keeps every file.
   *
   * @param array{source: string} $parameters
   *   The parameters.
   */
  #[Groups(['revision'])]
  public function benchExportFilesWithoutChanges(array $parameters): void {
    $this->runExport('keep-all', $parameters['source']);
  }

  /**
   * Measure an export with the Drupal preset, which creates the dummies.
   *
   * @param array{source: string} $parameters
   *   The parameters.
   */
  #[Groups(['revision'])]
  public function benchExportFilesWithDrupalPreset(array $parameters): void {
    $this->runExport('drupal', $parameters['source']);
  }

  /**
   * Export a directory with a profile and an empty cache.
   */
  protected function runExport(string $profile, string $source): void {
    $this->runApplication(['export', 'files', '--config=' . $this->getConfig('files.yml'), '--profile=' . $profile, '--cache-dir=' . static::getDirectory() . '/cache', $source, static::getDirectory() . '/copy']);
  }

}
