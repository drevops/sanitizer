<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Unit;

use AlexSkrypnyk\PhpunitHelpers\UnitTestCase;
use DrevOps\Sanitizer\Report\Report;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Unit test for the Report class.
 */
#[CoversClass(Report::class)]
final class ReportTest extends UnitTestCase {

  public function testCounts(): void {
    $report = (new Report())->addCount('Files kept', 12)->addCount('Files replaced', 0);

    $this->assertSame(['Files kept: 12', 'Files replaced: 0'], $report->getLines());
  }

  #[DataProvider('dataProviderNames')]
  public function testNames(array $names, array $expected): void {
    $this->assertSame($expected, (new Report())->addNames('Tables', $names)->getLines());
  }

  public static function dataProviderNames(): \Iterator {
    yield 'none' => [[], ['Tables: 0']];
    yield 'without parts' => [['log' => [], 'cache' => []], ['Tables: 2', '  cache', '  log']];
    yield 'with parts' => [['log' => ['message'], 'customer' => ['name', 'email']], ['Tables: 2', '  customer: email, name', '  log: message']];
    yield 'numbers as names' => [['20' => ['2', '10'], '3' => []], ['Tables: 2', '  20: 10, 2', '  3']];
  }

  public function testEmpty(): void {
    $this->assertSame([], (new Report())->getLines());
  }

}
