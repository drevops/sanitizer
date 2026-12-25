<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Benchmark;

use DrevOps\Sanitizer\Application;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\Groups;
use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\ParamProviders;
use PhpBench\Attributes\Revs;
use Smile\GdprDump\AppKernel;
use Smile\GdprDump\Converter\ConverterBuilder;
use Smile\GdprDump\Converter\ConverterFactory;
use Smile\GdprDump\Converter\ConverterInterface;
use Smile\GdprDump\DependencyInjection\ConverterAliasResolver;
use Symfony\Component\Yaml\Yaml;

/**
 * Measures converters of the Drupal preset, without a database.
 *
 * The preset and the converters are the ones of the revision that the PHPBench
 * bootstrap file loads.
 */
#[BeforeMethods('setUp')]
#[Groups(['converter'])]
#[Iterations(1)]
#[ParamProviders('provideColumns')]
#[Revs(5)]
class ConverterBench {

  /**
   * How many rows a measured call converts.
   */
  protected const int ROWS = 10000;

  /**
   * The converter of the column.
   */
  protected ConverterInterface $converter;

  /**
   * Build the converter of a column.
   *
   * @param array{table: string, column: string, row: array<string, scalar>} $parameters
   *   The parameters.
   */
  public function setUp(array $parameters): void {
    // PHPBench turns this off, but the app runs with it.
    gc_enable();

    $root = dirname((string) (new \ReflectionClass(Application::class))->getFileName(), 2);
    /** @var array{tables: array<string, array{converters: array<string, array<string, mixed>>}>} $preset */
    $preset = Yaml::parseFile($root . '/resources/presets/drupal.yml');

    $kernel = new AppKernel();
    $kernel->boot();

    $builder = new ConverterBuilder(new ConverterFactory($kernel->getContainer(), new ConverterAliasResolver()));
    $this->converter = $builder->build($preset['tables'][$parameters['table']]['converters'][$parameters['column']]);
  }

  /**
   * Provide columns with different kinds of rules.
   *
   * @return \Iterator<string, array{table: string, column: string, row: array<string, scalar>}>
   *   The parameters.
   */
  public function provideColumns(): \Iterator {
    yield 'email of a user' => ['table' => 'users_field_data', 'column' => 'mail', 'row' => ['uid' => 5, 'mail' => 'person5@mail.example']];
    yield 'password of a user' => ['table' => 'users_field_data', 'column' => 'pass', 'row' => ['uid' => 5, 'pass' => '$2y$10$abcdefghijklmnopqrstuvwxyzabcdefghijklmnopqrstuvwxyz1']];
    yield 'name of a visitor' => ['table' => 'comment_field_data', 'column' => 'name', 'row' => ['uid' => 0, 'name' => 'Visitor 5']];
  }

  /**
   * Measure the conversion of a column in many rows.
   *
   * @param array{table: string, column: string, row: array<string, scalar>} $parameters
   *   The parameters.
   */
  public function benchConvertColumn(array $parameters): void {
    $value = $parameters['row'][$parameters['column']];
    $context = ['row_data' => $parameters['row'], 'processed_data' => []];

    for ($row = 0; $row < static::ROWS; $row++) {
      $this->converter->convert($value, $context);
    }
  }

}
