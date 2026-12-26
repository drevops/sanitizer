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
      $result = $round === NULL ? '<errors><error>No connection</error></errors>' : sprintf('<iteration time-net="%d" time-revs="2" mem-peak="%d"/>', $round[0] * 2, $round[1]);
      File::dump(self::$sut . '/result.xml', '<phpbench><suite><benchmark class="Bench"><subject name="benchExportWithoutRules"><variant><parameter-set name="small, 10 MB"/>' . $result . '</variant></subject></benchmark></suite></phpbench>');
      $results->addFile(self::$sut . '/result.xml');
    }

    return $results;
  }

}
