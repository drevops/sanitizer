<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration;

use AlexSkrypnyk\File\File;
use DrevOps\Sanitizer\Tests\Benchmark\Comparison;
use DrevOps\Sanitizer\Tests\Benchmark\Results;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Integration test for the comparison of PHPBench results.
 */
#[CoversNothing]
final class BenchmarkComparisonTest extends IntegrationTestCase {

  #[DataProvider('dataProviderComparison')]
  public function testComparison(array $before, array $after, string $expected_row, array $expected_regressions): void {
    $comparison = new Comparison($this->createResults($after), $this->createResults($before));

    $this->assertSame([
      '| Benchmark | Time before | Time after | Change | Memory before | Memory after | Change |',
      '|---|--:|--:|--:|--:|--:|--:|',
      $expected_row,
    ], $comparison->getTable());
    $this->assertSame($expected_regressions, $comparison->getRegressions());
  }

  public static function dataProviderComparison(): \Iterator {
    $name = 'Export without rules: small, 10 MB';
    $time_limit = Comparison::TIME_THRESHOLD;
    $memory_limit = Comparison::MEMORY_THRESHOLD;

    yield 'same' => [[[200000, 10000000]], [[200000, 10000000]], sprintf('| %s | 200.0 ms | 200.0 ms | +0.0%% | 10.0 MB | 10.0 MB | +0.0%% |', $name), []];
    yield 'faster, less memory' => [[[2000000, 10000000]], [[1000000, 5000000]], sprintf('| %s | 2.00 s | 1.00 s | -50.0%% | 10.0 MB | 5.0 MB | -50.0%% |', $name), []];
    yield 'slower' => [[[1000000, 10000000]], [[1500000, 10000000]], sprintf('| %s | 1.00 s | 1.50 s | ❌ +50.0%% | 10.0 MB | 10.0 MB | +0.0%% |', $name), [sprintf('%s: 50.0%% slower, and the limit is %d%%.', $name, $time_limit)]];
    yield 'more memory' => [[[1000000, 10000000]], [[1000000, 20000000]], sprintf('| %s | 1.00 s | 1.00 s | +0.0%% | 10.0 MB | 20.0 MB | ❌ +100.0%% |', $name), [sprintf('%s: 100.0%% more memory, and the limit is %d%%.', $name, $memory_limit)]];
    yield 'below the thresholds' => [[[1000000, 10000000]], [[1040000, 10400000]], sprintf('| %s | 1.00 s | 1.04 s | +4.0%% | 10.0 MB | 10.4 MB | +4.0%% |', $name), []];
    yield 'exactly at the thresholds' => [[[1000000, 20000000]], [[1000000 * (1 + $time_limit / 100), 20000000 * (1 + $memory_limit / 100)]], sprintf('| %s | 1.00 s | %.2f s | %+.1f%% | 20.0 MB | %.1f MB | %+.1f%% |', $name, 1 + $time_limit / 100, $time_limit, 20 * (1 + $memory_limit / 100), $memory_limit), []];
    yield 'median of an odd number of rounds' => [[[1000000, 10000000], [9000000, 10000000], [1000000, 10000000]], [[1000000, 10000000], [1000000, 10000000], [7000000, 10000000]], sprintf('| %s | 1.00 s | 1.00 s | +0.0%% | 10.0 MB | 10.0 MB | +0.0%% |', $name), []];
    yield 'median of an even number of rounds' => [[[1000000, 10000000], [2000000, 10000000]], [[1000000, 10000000], [2000000, 10000000]], sprintf('| %s | 1.50 s | 1.50 s | +0.0%% | 10.0 MB | 10.0 MB | +0.0%% |', $name), []];
    yield 'failed on the base' => [[NULL], [[200000, 10000000]], sprintf('| %s | - | 200.0 ms | new | - | 10.0 MB | new |', $name), []];
    yield 'failed once on the base' => [[[200000, 10000000], NULL], [[200000, 10000000]], sprintf('| %s | - | 200.0 ms | new | - | 10.0 MB | new |', $name), []];
    yield 'not in the base' => [[], [[200000, 10000000]], sprintf('| %s | - | 200.0 ms | new | - | 10.0 MB | new |', $name), []];
  }

  public function testHeadOnly(): void {
    $comparison = new Comparison($this->createResults([[200000, 10000000]]));

    $this->assertSame(['| Benchmark | Time | Peak memory |', '|---|--:|--:|', '| Export without rules: small, 10 MB | 200.0 ms | 10.0 MB |'], $comparison->getTable());
    $this->assertSame([], $comparison->getRegressions());
  }

  #[DataProvider('dataProviderReferenceTable')]
  public function testReferenceTable(?array $references, array $head, array $expected): void {
    $comparison = new Comparison($this->createNamedResults($head), NULL, $references === NULL ? NULL : $this->createNamedResults($references));

    $this->assertSame($expected, $comparison->getReferenceTable());
    $this->assertSame([], $comparison->getRegressions());
  }

  public static function dataProviderReferenceTable(): \Iterator {
    $header = ['| Data | Without Sanitizer | Sanitizer, nothing replaced | Sanitizer, `drupal` preset |', '|---|--:|--:|--:|'];
    $database = ['benchExportWithoutRules' => ['small, 10 MB' => 3000000], 'benchExportWithDrupalPreset' => ['small, 10 MB' => 500000]];

    yield 'no references' => [NULL, $database, []];
    yield 'empty references' => [[], $database, []];
    yield 'database' => [['benchDumpWithMysqldump' => ['small, 10 MB' => 1000000]], $database, [...$header, '| small, 10 MB | `mysqldump`: 1.00 s | 3.00 s (3.0x) | 500.0 ms (0.5x) |']];
    yield 'files' => [
      ['benchCopyWithCp' => ['1,000 files' => 200000, '5,000 files' => 1000000]],
      ['benchExportFilesWithoutChanges' => ['1,000 files' => 300000, '5,000 files' => 1500000], 'benchExportFilesWithDrupalPreset' => ['1,000 files' => 400000, '5,000 files' => 2000000]],
      [...$header, '| 1,000 files | `cp`: 200.0 ms | 300.0 ms (1.5x) | 400.0 ms (2.0x) |', '| 5,000 files | `cp`: 1.00 s | 1.50 s (1.5x) | 2.00 s (2.0x) |'],
    ];
    yield 'failed export' => [['benchCopyWithCp' => ['1,000 files' => 200000]], ['benchExportFilesWithoutChanges' => ['1,000 files' => 200000], 'benchExportFilesWithDrupalPreset' => ['1,000 files' => NULL]], [...$header, '| 1,000 files | `cp`: 200.0 ms | 200.0 ms (1.0x) | - |']];
    yield 'failed reference' => [['benchCopyWithCp' => ['1,000 files' => NULL]], [], []];
  }

  public function testErrors(): void {
    $results = $this->createResults([[200000, 10000000], NULL]);

    $this->assertSame([], $results->getNames());
    $this->assertSame(['Export without rules: small, 10 MB' => 'No connection'], $results->getErrors());
  }

  /**
   * Create results from 1 PHPBench file for each round.
   *
   * @param array<array{int|float, int|float}|null> $rounds
   *   The time of 2 calls in microseconds and the memory in bytes. NULL for a
   *   failed round.
   */
  protected function createResults(array $rounds): Results {
    $results = new Results();

    foreach ($rounds as $round) {
      $this->addResult($results, 'benchExportWithoutRules', 'small, 10 MB', $round);
    }

    return $results;
  }

  /**
   * Create results from the time of several benchmarks.
   *
   * @param array<string, array<string, int|null>> $times
   *   The time in microseconds, or NULL for a failure, keyed by the method and
   *   the name of its data.
   */
  protected function createNamedResults(array $times): Results {
    $results = new Results();

    foreach ($times as $method => $variants) {
      foreach ($variants as $data => $time) {
        $this->addResult($results, $method, $data, $time === NULL ? NULL : [$time, 10000000]);
      }
    }

    return $results;
  }

  /**
   * Add 1 PHPBench file with 1 benchmark.
   *
   * @param \DrevOps\Sanitizer\Tests\Benchmark\Results $results
   *   The results to add to.
   * @param string $method
   *   The method of the benchmark.
   * @param string $data
   *   The name of its data.
   * @param array{int|float, int|float}|null $round
   *   The time of 2 calls in microseconds and the memory in bytes, or NULL for
   *   a failure.
   */
  protected function addResult(Results $results, string $method, string $data, ?array $round): void {
    $result = $round === NULL ? '<errors><error>No connection</error></errors>' : sprintf('<iteration time-net="%d" time-revs="2" mem-peak="%d"/>', $round[0] * 2, $round[1]);
    File::dump(self::$sut . '/result.xml', sprintf('<phpbench><suite><benchmark class="Bench"><subject name="%s"><variant><parameter-set name="%s"/>%s</variant></subject></benchmark></suite></phpbench>', $method, $data, $result));
    $results->addFile(self::$sut . '/result.xml');
  }

}
