<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Benchmark;

use DrevOps\Sanitizer\Application;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\Groups;
use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\ParamProviders;
use PhpBench\Attributes\Revs;
use PhpBench\Attributes\Timeout;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\BufferedOutput;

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

  /**
   * The sizes of the databases in gigabytes, keyed by their name.
   */
  public const array SIZES = ['small' => 0.01, 'medium' => 0.2, 'large' => 1.0];

  /**
   * The start of the database names, when no variable sets it.
   */
  public const string DEFAULT_PREFIX = 'benchmark';

  /**
   * Path to the configuration file with the profiles.
   */
  protected string $config;

  /**
   * Use the configuration of the measured revision, if it has one.
   */
  public function setUp(): void {
    // PHPBench turns this off, but the app runs with it.
    gc_enable();

    $config = dirname((string) (new \ReflectionClass(Application::class))->getFileName(), 2) . '/tests/benchmark/sanitizer.yml';
    $this->config = is_file($config) ? $config : __DIR__ . '/sanitizer.yml';
  }

  /**
   * Provide the name of each database.
   *
   * @return \Iterator<string, array{database: string}>
   *   The parameters.
   */
  public function provideDatabases(): \Iterator {
    foreach (static::SIZES as $name => $size) {
      yield sprintf('%s, %s', $name, $size < 1 ? $size * 1000 . ' MB' : $size . ' GB') => ['database' => (getenv('SANITIZER_DB_DATABASE') ?: static::DEFAULT_PREFIX) . '_' . $name];
    }
  }

  /**
   * Measure an export without rules.
   *
   * @param array{database: string} $parameters
   *   The parameters.
   */
  public function benchExportWithoutRules(array $parameters): void {
    $this->run(['export', 'db', '--profile=no-rules', '--database=' . $parameters['database'], '/dev/null']);
  }

  /**
   * Measure an export with the Drupal preset.
   *
   * @param array{database: string} $parameters
   *   The parameters.
   */
  public function benchExportWithDrupalPreset(array $parameters): void {
    $this->run(['export', 'db', '--profile=drupal', '--database=' . $parameters['database'], '/dev/null']);
  }

  /**
   * Measure a check of the rules in the Drupal preset.
   *
   * @param array{database: string} $parameters
   *   The parameters.
   */
  public function benchCheckWithDrupalPreset(array $parameters): void {
    $this->run(['check', 'db', '--profile=drupal', '--database=' . $parameters['database']]);
  }

  /**
   * Run a command of the application in this process.
   *
   * @param list<string> $arguments
   *   The command and its arguments.
   */
  protected function run(array $arguments): void {
    $application = new Application();
    $application->setAutoExit(FALSE);
    $output = new BufferedOutput();
    $exit_code = $application->run(new ArgvInput(['sanitizer', ...$arguments, '--config=' . $this->config, '--no-interaction']), $output);

    if ($exit_code !== 0) {
      throw new \RuntimeException(sprintf('The command "%s" failed with the exit code %d: %s', implode(' ', $arguments), $exit_code, $output->fetch()));
    }
  }

}
