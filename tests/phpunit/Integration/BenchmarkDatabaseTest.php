<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration;

use AlexSkrypnyk\File\File;
use DrevOps\Sanitizer\Tests\Benchmark\DatabaseBench;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Integration test for the data and the profiles of the benchmark.
 */
#[CoversNothing]
#[Group('database')]
final class BenchmarkDatabaseTest extends DatabaseTestCase {

  protected function setUp(): void {
    parent::setUp();

    $this->databaseAdmin->exec(sprintf("GRANT ALL ON `%s`.* TO '%s'@'%%'", $this->databaseSource, $this->databaseUser));
    $this->runFill();
    $this->assertProcessSuccessful();
  }

  #[DataProvider('dataProviderProfiles')]
  public function testProfiles(string $profile, string $expected, string $not_expected): void {
    $this->processRun('./bin/sanitizer', ['--no-interaction', 'export', 'db', '--config=tests/benchmark/sanitizer.yml', '--profile=' . $profile], [], $this->getVariables());

    $this->assertProcessSuccessful();
    $dump = $this->processGet()->getOutput();
    $this->assertDump($dump);
    $this->assertStringContainsString($expected, $dump);
    $this->assertStringNotContainsString($not_expected, $dump);
    $this->databaseLoad($this->databaseTarget, $dump);
    $this->assertCount(50, $this->databaseFetch($this->databaseTarget, 'SELECT DISTINCT value FROM webform_submission_data'));
  }

  public static function dataProviderProfiles(): \Iterator {
    yield 'no rules' => ['no-rules', 'visitor1@mail.example', 'benchmark_'];
    yield 'preset' => ['drupal', 'user+1@localhost.localdomain', 'visitor1@mail.example'];
    yield 'random' => ['table-random', 'webform_submission_data', 'person1@mail.example'];
    yield 'unique' => ['table-unique', 'webform_submission_data', 'person1@mail.example'];
    yield 'row ID' => ['table-row-id', 'user+50@localhost.localdomain', 'person1@mail.example'];
  }

  public function testOwnExport(): void {
    $file = self::$sut . '/dump.sql';
    $this->processRun('php', ['tests/benchmark/benchmark.php', 'export', $file], [], $this->getVariables());

    $this->assertProcessSuccessful();
    $this->databaseLoad($this->databaseTarget, File::read($file));

    foreach (['webform_submission_data', 'cache_render', 'comment__comment_body'] as $table) {
      $query = sprintf('CHECKSUM TABLE %s', $table);
      $this->assertSame($this->databaseFetch($this->databaseSource, $query)[0]['Checksum'], $this->databaseFetch($this->databaseTarget, $query)[0]['Checksum']);
    }
  }

  public function testFillRefusesDatabaseWithTables(): void {
    $this->runFill();

    $this->assertSame(1, $this->processGet()->getExitCode());
    $this->assertStringContainsString('is not empty', $this->processGet()->getErrorOutput());
  }

  public function testCompare(): void {
    $variables = [
      'SANITIZER_DB_USER' => getenv('SANITIZER_TEST_DB_USER') ?: 'root',
      'SANITIZER_DB_PASSWORD' => getenv('SANITIZER_TEST_DB_PASSWORD') ?: '',
    ] + $this->getVariables();
    array_push($this->databaseNames, ...array_map(fn(string $name): string => $this->databaseSource . '_' . $name, array_keys(DatabaseBench::SIZES)));

    $this->processRun('php', ['tests/benchmark/benchmark.php', 'prepare', '--scale=0.001'], [], $variables);
    $this->assertProcessSuccessful();

    $this->processRun('php', ['tests/benchmark/benchmark.php', 'compare', '--rounds=1'], [], $variables, 120);
    $this->assertProcessSuccessful();
    $output = $this->processGet()->getOutput();

    foreach (['small, 10 MB', 'medium, 200 MB', 'large, 1 GB'] as $size) {
      $this->assertStringContainsString('| Export without rules: ' . $size . ' |', $output);
      $this->assertStringContainsString('| Export with Drupal preset: ' . $size . ' |', $output);
      $this->assertStringContainsString('| Check with Drupal preset: ' . $size . ' |', $output);
    }

    $this->assertStringContainsString('| Convert column: email of a user |', $output);
  }

  /**
   * Fill the source database with a small part of the 10 GB data.
   */
  protected function runFill(): void {
    $this->processRun('php', ['tests/benchmark/benchmark.php', 'fill', '--size=0.0001'], [], $this->getVariables());
  }

}
