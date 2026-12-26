<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration;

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
    yield 'replacements' => ['replace', 'user+1@localhost.localdomain', 'person1@mail.example'];
    yield 'random' => ['table-random', 'webform_submission_data', 'person1@mail.example'];
    yield 'faker' => ['table-faker', 'webform_submission_data', 'person1@mail.example'];
    yield 'row ID' => ['table-row-id', 'user+50@localhost.localdomain', 'person1@mail.example'];
  }

  public function testReplacementsKeepEveryRow(): void {
    $this->processRun('./bin/sanitizer', ['--no-interaction', 'export', 'db', '--config=tests/benchmark/sanitizer.yml', '--profile=replace'], [], $this->getVariables());
    $this->assertProcessSuccessful();
    $this->databaseLoad($this->databaseTarget, $this->processGet()->getOutput());

    foreach (array_column($this->databaseFetch($this->databaseSource, 'SELECT TABLE_NAME AS name FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE()'), 'name') as $table) {
      $sql = sprintf('SELECT COUNT(*) AS rows_count FROM `%s`', $table);
      $this->assertSame($this->databaseFetch($this->databaseSource, $sql), $this->databaseFetch($this->databaseTarget, $sql), $table);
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
      'SANITIZER_BENCHMARK_DIR' => self::$sut . '/files',
    ] + $this->getVariables();
    array_push($this->databaseNames, ...array_map(fn(string $name): string => $this->databaseSource . '_' . $name, array_keys(DatabaseBench::SIZES)));

    $this->processRun('php', ['tests/benchmark/benchmark.php', 'prepare', '--scale=0.001'], [], $variables);
    $this->assertProcessSuccessful();

    $this->processRun('php', ['tests/benchmark/benchmark.php', 'compare', '--rounds=1'], [], $variables, 240, 120);
    $this->assertProcessSuccessful();
    $output = $this->processGet()->getOutput();

    foreach (['small, 10 MB', 'medium, 200 MB', 'large, 1 GB'] as $size) {
      $this->assertStringContainsString('| Export without rules: ' . $size . ' |', $output);
      $this->assertStringContainsString('| Export with Drupal preset: ' . $size . ' |', $output);
      $this->assertStringContainsString('| Export with replacements: ' . $size . ' |', $output);
      $this->assertStringContainsString('| Check with Drupal preset: ' . $size . ' |', $output);
      $this->assertStringContainsString('| ' . $size . ' | `mysqldump`: ', $output);
    }

    foreach (['1,000 files', '5,000 files', '10,000 files'] as $count) {
      $this->assertStringContainsString('| Export files without changes: ' . $count . ' |', $output);
      $this->assertStringContainsString('| Export files with dummies: ' . $count . ' |', $output);
      $this->assertStringContainsString('| ' . $count . ' | `cp`: ', $output);
    }

    $this->assertStringContainsString('| Replace column: email of a user |', $output);
  }

  /**
   * Fill the source database with a small part of the 10 GB data.
   */
  protected function runFill(): void {
    $this->processRun('php', ['tests/benchmark/benchmark.php', 'fill', '--size=0.0001'], [], $this->getVariables());
  }

}
