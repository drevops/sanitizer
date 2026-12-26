<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Benchmark;

use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\Groups;
use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\ParamProviders;
use PhpBench\Attributes\Revs;
use PhpBench\Attributes\Timeout;

// The autoloader belongs to the measured revision, which may lack these traits.
require_once __DIR__ . '/ApplicationTrait.php';
require_once __DIR__ . '/ConnectionTrait.php';

/**
 * Measures the database commands on the databases that "prepare" fills.
 *
 * The application is the one that the PHPBench bootstrap file loads, which can
 * be another revision. This class therefore uses only its command line, and no
 * other class of the benchmark.
 */
#[BeforeMethods('setUp')]
#[Groups(['database'])]
#[Iterations(1)]
#[ParamProviders('provideDatabases')]
#[Revs(1)]
#[Timeout(600)]
class DatabaseBench {

  use ApplicationTrait;
  use ConnectionTrait;

  /**
   * The sizes of the databases in gigabytes, keyed by their name.
   */
  public const array SIZES = ['small' => 0.01, 'medium' => 0.2, 'large' => 1.0];

  /**
   * The start of the database names, when no variable sets it.
   */
  public const string DEFAULT_PREFIX = 'benchmark';

  /**
   * Use the same settings of PHP as the app.
   */
  public function setUp(): void {
    // PHPBench turns this off, but the app runs with it.
    gc_enable();
  }

  /**
   * Provide the name of each database.
   *
   * @return \Iterator<string, array{database: string}>
   *   The parameters.
   */
  public function provideDatabases(): \Iterator {
    foreach (static::SIZES as $name => $size) {
      yield sprintf('%s, %s', $name, $size < 1 ? $size * 1000 . ' MB' : $size . ' GB') => ['database' => $this->getVariable('DATABASE', static::DEFAULT_PREFIX) . '_' . $name];
    }
  }

  /**
   * Measure a dump without Sanitizer.
   *
   * @param array{database: string} $parameters
   *   The parameters.
   */
  #[Groups(['reference'])]
  public function benchDumpWithMysqldump(array $parameters): void {
    $this->runProgram($this->createDumpCommand($parameters['database'], '/dev/null'), ['MYSQL_PWD' => $this->getVariable('PASSWORD')]);
  }

  /**
   * Measure an export without rules.
   *
   * @param array{database: string} $parameters
   *   The parameters.
   */
  #[Groups(['revision'])]
  public function benchExportWithoutRules(array $parameters): void {
    $this->runApplication(['export', 'db', '--config=' . $this->getConfig('sanitizer.yml'), '--profile=no-rules', '--database=' . $parameters['database'], '/dev/null']);
  }

  /**
   * Measure an export of every row that replaces the personal data.
   *
   * @param array{database: string} $parameters
   *   The parameters.
   */
  #[Groups(['revision'])]
  public function benchExportWithReplacements(array $parameters): void {
    $this->runApplication(['export', 'db', '--config=' . $this->getConfig('sanitizer.yml'), '--profile=replace', '--database=' . $parameters['database'], '/dev/null']);
  }

  /**
   * Measure an export with the Drupal preset, which empties some tables.
   *
   * @param array{database: string} $parameters
   *   The parameters.
   */
  #[Groups(['revision'])]
  public function benchExportWithDrupalPreset(array $parameters): void {
    $this->runApplication(['export', 'db', '--config=' . $this->getConfig('sanitizer.yml'), '--profile=drupal', '--database=' . $parameters['database'], '/dev/null']);
  }

  /**
   * Measure a check of the rules in the Drupal preset.
   *
   * @param array{database: string} $parameters
   *   The parameters.
   */
  #[Groups(['revision'])]
  public function benchCheckWithDrupalPreset(array $parameters): void {
    $this->runApplication(['check', 'db', '--config=' . $this->getConfig('sanitizer.yml'), '--profile=drupal', '--database=' . $parameters['database']]);
  }

}
