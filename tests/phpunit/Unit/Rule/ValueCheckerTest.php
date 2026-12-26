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
    yield 'unsigned' => ['int', 'int(10) unsigned', NULL, ['4294967295', '0'], ['4294967296', '-1', '1e309']];
    yield 'bigint' => ['bigint', 'bigint', NULL, ['9223372036854775807', '-9223372036854775808'], ['9223372036854775808', '-9223372036854775809']];
    yield 'unsigned bigint' => ['bigint', 'bigint unsigned', NULL, ['18446744073709551615'], ['18446744073709551616']];
    yield 'bit' => ['bit', 'bit(3)', NULL, ['7'], ['8', '-1', '0.5']];
    yield 'bit as large as a PHP integer' => ['bit', 'bit(63)', NULL, ['1', '9223372036854775807'], ['9223372036854775808']];
    yield 'wide bit' => ['bit', 'bit(64)', NULL, ['18446744073709551615'], ['18446744073709551616']];
    yield 'decimal' => ['decimal', 'decimal(5,2)', NULL, ['999.99', '-999.99', '0.123', '999.994'], ['1000', '-1000', '999.995', '-999.995']];
    yield 'decimal without a fraction' => ['decimal', 'decimal(2,0)', NULL, ['99', '99.4'], ['100', '99.5']];
    yield 'float' => ['float', 'float', NULL, ['3.4e38', '0.5'], ['3.5e38', 'text']];
    yield 'float with a scale' => ['float', 'float(5,2)', NULL, ['999.99', '999.994', '-0.123'], ['1000', '-1000', '999.995']];
    yield 'double with a scale' => ['double', 'double(5,2) unsigned', NULL, ['999.99'], ['1000', '-1']];
    yield 'float with only a precision' => ['float', 'float(5)', NULL, ['3.4e38'], ['3.5e38']];
    yield 'float with a large scale' => ['float', 'float(60,2)', NULL, ['3.4e38'], ['3.5e38']];
    yield 'double' => ['double', 'double', NULL, ['1.7e308', '-5'], ['']];
    yield 'json' => ['json', 'json', NULL, ['{}', '"a"', 'null'], ['', 'text', '{']];
    yield 'enum' => ['enum', "enum('a','it''s','b,c')", NULL, ['a', 'A', "it's", 'b,c'], ['', 'b', 'a,it']];
    yield 'set' => ['set', "set('a','b')", NULL, ['', 'a', 'b,a'], ['c', 'a,c']];
    yield 'date' => ['date', 'date', NULL, ['2026-12-31', '0000-00-00'], ['2026-02-30', '31.12.2026', '']];
    yield 'datetime' => ['datetime', 'datetime(6)', NULL, ['2026-12-31', '2026-12-31 23:59:59', '2026-12-31T23:59', '2026-12-31 23:59:59.123456'], ['2026-12-31 24:00:00', '2026-13-01 00:00:00', 'now', '']];
    yield 'timestamp' => [
      'timestamp',
      'timestamp',
      NULL,
      ['2026-12-31 23:59:59', '1970-01-01 00:00:01', '2038-01-19T03:14:07', '2038-01-19 03:14:07.999999', '2038-01-19', '0000-00-00 00:00:00'],
      ['text', '1970-01-01', '1970-01-01 00:00:00', '1969-12-31', '2038-01-19 03:14:08', '2038-01-20', '2500-01-01 00:00:00'],
    ];
    yield 'datetime outside the range of a timestamp' => ['datetime', 'datetime', NULL, ['2500-01-01 00:00:00', '1900-01-01'], []];
    yield 'time' => ['time', 'time', NULL, ['23:59:59', '-838:59:59', '10:00'], ['839:00:00', '10', '']];
    yield 'year' => ['year', 'year', NULL, ['2026', '0', '1901'], ['1900', '2156', 'text']];
    yield 'unknown type' => ['inet6', 'inet6', NULL, ['anything'], []];
  }

  #[DataProvider('dataProviderCollation')]
  public function testCollation(string $collation, bool $expected): void {
    foreach ([['enum', 'STAFF'], ['set', 'guest,STAFF']] as [$data_type, $value]) {
      $column = new Column('a', $data_type, $data_type . "('staff','guest')", TRUE, FALSE, NULL, $collation);

      $this->assertSame($expected, (new ValueChecker())->getProblem($column, $value) === NULL);
      $this->assertNull((new ValueChecker())->getProblem($column, 'staff'));
    }
  }

  public static function dataProviderCollation(): \Iterator {
    yield 'any case' => ['utf8mb4_0900_ai_ci', TRUE];
    yield 'bytes' => ['utf8mb4_bin', FALSE];
    yield 'case' => ['utf8mb4_0900_as_cs', FALSE];
    yield 'binary' => ['binary', FALSE];
  }

  #[DataProvider('dataProviderMaxNumber')]
  public function testMaxNumber(string $data_type, string $definition, string $expected): void {
    $this->assertSame($expected, (new ValueChecker())->getMaxNumber(new Column('a', $data_type, $definition)));
  }

  public static function dataProviderMaxNumber(): \Iterator {
    yield 'integer' => ['smallint', 'smallint', '32767'];
    yield 'zerofill' => ['mediumint', 'mediumint(8) unsigned zerofill', '16777215'];
    yield 'bit without a size' => ['bit', 'bit', '1'];
    yield 'bit below a PHP integer' => ['bit', 'bit(62)', '4611686018427387903'];
    yield 'bit as large as a PHP integer' => ['bit', 'bit(63)', '9223372036854775807'];
    yield 'bit above a PHP integer' => ['bit', 'bit(64)', '18446744073709551615'];
    yield 'decimal' => ['decimal', 'decimal(4,1) unsigned', '0999.9'];
    yield 'decimal with only a fraction' => ['decimal', 'decimal(2,2)', '0.99'];
    yield 'decimal without a fraction' => ['decimal', 'decimal(2,0)', '099'];
    yield 'double' => ['double', 'double', '1.7976931348623157E+308'];
  }

}
