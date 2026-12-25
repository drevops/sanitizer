<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Functional;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Functional test for the data and the profiles of the benchmark.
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

  public function testFillRefusesDatabaseWithTables(): void {
    $this->runFill();

    $this->assertSame(1, $this->processGet()->getExitCode());
    $this->assertStringContainsString('is not empty', $this->processGet()->getErrorOutput());
  }

  /**
   * Fill the source database with a small part of the 10 GB data.
   */
  protected function runFill(): void {
    $this->processRun('php', ['tests/benchmark/benchmark.php', 'fill', '--size=0.0001'], [], $this->getVariables());
  }

}
