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
    $this->assertSame([], $report->getWarnings());
    $this->assertSame(['Check this.'], $report->addWarning('Check this.')->getWarnings());
    $this->assertCount(2, $report->getLines());
  }

  #[DataProvider('dataProviderNames')]
  public function testNames(array $names, array $expected): void {
    $this->assertSame($expected, (new Report())->addNames('Tables', $names)->getLines());
  }

  public static function dataProviderNames(): \Iterator {
    yield 'none' => [[], ['Tables: 0']];
    yield 'without parts' => [['log' => [], 'cache' => []], ['Tables: 2', '  cache', '  log']];
    yield 'with parts' => [['log' => ['message'], 'customer' => ['name', 'email']], ['Tables: 2', '  customer: email, name', '  log: message']];
    yield 'control characters' => [["a\n  b: c" => ["\e[2J", "\u{9B}2J", "\x7F"]], ['Tables: 1', '  a\x0A  b: c: \x1B[2J, \x7F, \x9B2J']];
    yield 'marks for the direction of a text' => [["a\u{202E}b" => ["\u{2028}", "\u{2066}c\u{2069}"]], ['Tables: 1', '  a\u{202E}b: \u{2028}, \u{2066}c\u{2069}']];
    yield 'malformed UTF-8' => [["a\x9B2J" => [], "\xFFb" => []], ['Tables: 2', '  a\x9B2J', '  \xFFb']];
    yield 'letters outside ASCII' => [['café' => ['имя', '🎉']], ['Tables: 1', '  café: имя, 🎉']];
    yield 'numbers as names' => [['20' => ['2', '10'], '3' => []], ['Tables: 2', '  20: 10, 2', '  3']];
  }

  public function testEscapeLines(): void {
    $this->assertSame("first\\x1B[2J\nsecond\\x0D", Report::escapeLines("first\e[2J\nsecond\r"));
  }

  public function testEmpty(): void {
    $this->assertSame([], (new Report())->getLines());
  }

}
