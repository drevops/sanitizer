<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Unit\Rule;

use AlexSkrypnyk\PhpunitHelpers\UnitTestCase;
use DrevOps\Sanitizer\Database\Dump\Column;
use DrevOps\Sanitizer\Database\Rule\ValueChecker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Unit test for checking if a value fits a column.
 */
#[CoversClass(Column::class)]
#[CoversClass(ValueChecker::class)]
final class ValueCheckerTest extends UnitTestCase {

  #[DataProvider('dataProviderProblem')]
  public function testProblem(string $data_type, string $definition, ?int $max_length, array $fitting, array $not_fitting): void {
    $column = new Column('a', $data_type, $definition, TRUE, FALSE, $max_length);
    $checker = new ValueChecker();

    foreach ($fitting as $value) {
      $this->assertNull($checker->getProblem($column, $value), $value);
    }

    foreach ($not_fitting as $value) {
      $this->assertIsString($checker->getProblem($column, $value), $value);
    }
  }

  public static function dataProviderProblem(): \Iterator {
    yield 'varchar' => ['varchar', 'varchar(3)', 3, ['', 'abc', 'žžž'], ['abcd', 'žžžž']];
    yield 'text' => ['tinytext', 'tinytext', 5, ['abcde', 'žž'], ['žžž']];
    yield 'binary' => ['varbinary', 'varbinary(2)', 2, ["\x00\xFF"], ["\x00\xFF\x00"]];
    yield 'tinyint' => ['tinyint', 'tinyint(4)', NULL, ['127', '-128', '0', '1e2', '5.0'], ['128', '-129', '1.5', '', 'text']];
    yield 'unsigned' => ['int', 'int(10) unsigned', NULL, ['4294967295', '0'], ['4294967296', '-1']];
    yield 'bigint' => ['bigint', 'bigint', NULL, ['9223372036854775807', '-9223372036854775808'], ['9223372036854775808', '-9223372036854775809']];
    yield 'unsigned bigint' => ['bigint', 'bigint unsigned', NULL, ['18446744073709551615'], ['18446744073709551616']];
    yield 'bit' => ['bit', 'bit(3)', NULL, ['7'], ['8', '-1', '0.5']];
    yield 'wide bit' => ['bit', 'bit(64)', NULL, ['18446744073709551615'], ['18446744073709551616']];
    yield 'decimal' => ['decimal', 'decimal(5,2)', NULL, ['999.99', '-999.99', '0.123'], ['1000', '-1000']];
    yield 'decimal without a fraction' => ['decimal', 'decimal(2,0)', NULL, ['99'], ['100']];
    yield 'float' => ['float', 'float', NULL, ['3.4e38', '0.5'], ['3.5e38', 'text']];
    yield 'double' => ['double', 'double', NULL, ['1.7e308', '-5'], ['']];
    yield 'json' => ['json', 'json', NULL, ['{}', '"a"', 'null'], ['', 'text', '{']];
    yield 'enum' => ['enum', "enum('a','it''s','b,c')", NULL, ['a', 'A', "it's", 'b,c'], ['', 'b', 'a,it']];
    yield 'set' => ['set', "set('a','b')", NULL, ['', 'a', 'b,a'], ['c', 'a,c']];
    yield 'date' => ['date', 'date', NULL, ['2026-12-31', '0000-00-00'], ['2026-02-30', '31.12.2026', '']];
    yield 'datetime' => ['datetime', 'datetime(6)', NULL, ['2026-12-31', '2026-12-31 23:59:59', '2026-12-31T23:59', '2026-12-31 23:59:59.123456'], ['2026-12-31 24:00:00', '2026-13-01 00:00:00', 'now', '']];
    yield 'timestamp' => ['timestamp', 'timestamp', NULL, ['2026-12-31 23:59:59'], ['text']];
    yield 'time' => ['time', 'time', NULL, ['23:59:59', '-838:59:59', '10:00'], ['839:00:00', '10', '']];
    yield 'year' => ['year', 'year', NULL, ['2026', '0', '1901'], ['1900', '2156', 'text']];
    yield 'unknown type' => ['inet6', 'inet6', NULL, ['anything'], []];
  }

  #[DataProvider('dataProviderMaxNumber')]
  public function testMaxNumber(string $data_type, string $definition, string $expected): void {
    $this->assertSame($expected, (new ValueChecker())->getMaxNumber(new Column('a', $data_type, $definition)));
  }

  public static function dataProviderMaxNumber(): \Iterator {
    yield 'integer' => ['smallint', 'smallint', '32767'];
    yield 'zerofill' => ['mediumint', 'mediumint(8) unsigned zerofill', '16777215'];
    yield 'bit without a size' => ['bit', 'bit', '1'];
    yield 'decimal' => ['decimal', 'decimal(4,1) unsigned', '0999.9'];
    yield 'decimal with only a fraction' => ['decimal', 'decimal(2,2)', '0.99'];
    yield 'decimal without a fraction' => ['decimal', 'decimal(2,0)', '099'];
    yield 'double' => ['double', 'double', '1.7976931348623157E+308'];
  }

}
