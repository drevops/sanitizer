<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Benchmark;

use DrevOps\Sanitizer\Database\Dump\Column;
use DrevOps\Sanitizer\Database\Dump\RowTransformer;
use DrevOps\Sanitizer\Database\Dump\Table;
use DrevOps\Sanitizer\Database\Rule\ReplacementFactory;
use DrevOps\Sanitizer\Database\Rule\RuleParser;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\Groups;
use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\ParamProviders;
use PhpBench\Attributes\Revs;
use Symfony\Component\Yaml\Yaml;

/**
 * Measures rules of the Drupal preset, without a database.
 *
 * The preset and the replacements are the ones of the revision that the
 * PHPBench bootstrap file loads.
 */
#[BeforeMethods('setUp')]
#[Groups(['replacement', 'revision'])]
#[Iterations(1)]
#[ParamProviders('provideColumns')]
#[Revs(5)]
class ReplacementBench {

  /**
   * How many rows a measured call transforms.
   */
  protected const int ROWS = 10000;

  /**
   * Applies the rule of the column.
   */
  protected RowTransformer $transformer;

  /**
   * Build the rule of a column.
   *
   * @param array{table: string, column: string, value: string, uid: string} $parameters
   *   The parameters.
   */
  public function setUp(array $parameters): void {
    // PHPBench turns this off, but the app runs with it.
    gc_enable();

    // Another class would add code that the rules do not use to the memory.
    $root = dirname((string) (new \ReflectionClass(RuleParser::class))->getFileName(), 4);
    /** @var array{tables: array<string, mixed>} $preset */
    $preset = Yaml::parseFile($root . '/resources/presets/drupal.yml');
    $table = new Table($parameters['table'], '', [new Column('uid', 'int', 'int unsigned'), new Column($parameters['column'], 'varchar', 'varchar(255)', TRUE, FALSE, 255)]);

    // The rules of other tables can load code that this column doesn't use.
    // DatabaseBench measures the whole preset.
    foreach ((new RuleParser())->parse([$parameters['table'] => $preset['tables'][$parameters['table']]], 'tables') as $entry) {
      $this->transformer = new RowTransformer((new ReplacementFactory($table, array_intersect_key($entry->columns, [$parameters['column'] => TRUE])))->create());
    }
  }

  /**
   * Provide columns with different kinds of rules.
   *
   * @return \Iterator<string, array{table: string, column: string, value: string, uid: string}>
   *   The parameters.
   */
  public function provideColumns(): \Iterator {
    yield 'email of a user' => ['table' => 'users_field_data', 'column' => 'mail', 'value' => 'person5@mail.example', 'uid' => '5'];
    yield 'password of a user' => ['table' => 'users_field_data', 'column' => 'pass', 'value' => '$2y$10$abcdefghijklmnopqrstuvwxyzabcdefghijklmnopqrstuvwxyz1', 'uid' => '5'];
    yield 'name of a visitor' => ['table' => 'comment_field_data', 'column' => 'name', 'value' => 'Visitor 5', 'uid' => '0'];
  }

  /**
   * Measure the rule of a column in many rows.
   *
   * @param array{table: string, column: string, value: string, uid: string} $parameters
   *   The parameters.
   */
  public function benchReplaceColumn(array $parameters): void {
    for ($row = 0; $row < static::ROWS; $row++) {
      $this->transformer->transform([$parameters['uid'], $parameters['value']]);
    }
  }

}
