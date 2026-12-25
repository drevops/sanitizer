<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Unit\Dump;

use AlexSkrypnyk\PhpunitHelpers\UnitTestCase;
use DrevOps\Sanitizer\Database\Dump\Column;
use DrevOps\Sanitizer\Database\Dump\ColumnType;
use DrevOps\Sanitizer\Database\Dump\Identifier;
use DrevOps\Sanitizer\Database\Dump\SqlWriter;
use DrevOps\Sanitizer\Database\Dump\Table;
use DrevOps\Sanitizer\Database\Dump\Trigger;
use DrevOps\Sanitizer\Database\Dump\View;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Unit test for writing the parts of a dump as SQL.
 */
#[CoversClass(SqlWriter::class)]
#[CoversClass(ColumnType::class)]
#[CoversClass(Column::class)]
#[CoversClass(Identifier::class)]
#[CoversClass(Table::class)]
#[CoversClass(Trigger::class)]
#[CoversClass(View::class)]
final class SqlWriterTest extends UnitTestCase {

  #[DataProvider('dataProviderValue')]
  public function testValue(string $data_type, ?string $value, string $expected): void {
    $table = new Table('member', '', [new Column('value', ColumnType::fromDataType($data_type))]);

    $sql = $this->write(static fn(SqlWriter $writer) => $writer->writeRows($table, [[$value]]));

    $this->assertStringContainsString("\nINSERT INTO `member` (`value`) VALUES (" . $expected . ");\n", $sql);
  }

  public static function dataProviderValue(): \Iterator {
    yield 'number' => ['int', '42', '42'];
    yield 'negative number' => ['DECIMAL', '-1.50', '-1.50'];
    yield 'number with an exponent' => ['double', '-1.7976931348623157e308', '-1.7976931348623157e308'];
    yield 'bits' => ['bit', '18446744073709551615', '18446744073709551615'];
    yield 'number, NULL' => ['int', NULL, 'NULL'];
    yield 'number replaced with text' => ['int', '1); DROP TABLE member; --', "'1); DROP TABLE member; --'"];
    yield 'number replaced with an empty text' => ['int', '', "''"];
    yield 'text' => ['varchar', "it's", "'it\\'s'"];
    yield 'text that looks like a number' => ['varchar', '007', "'007'"];
    yield 'text, empty' => ['text', '', "''"];
    yield 'text, NULL' => ['text', NULL, 'NULL'];
    yield 'text with the word NULL' => ['text', 'NULL', "'NULL'"];
    yield 'date' => ['date', '0000-00-00', "'0000-00-00'"];
    yield 'type that is not known' => ['uuid', '123e4567', "'123e4567'"];
    yield 'binary' => ['longblob', "\x00\xFF'", '0x00ff27'];
    yield 'binary, empty' => ['varbinary', '', "''"];
    yield 'binary, NULL' => ['blob', NULL, 'NULL'];
    yield 'geometry on MySQL' => ['geomcollection', "\x01", '0x01'];
    yield 'geometry on MariaDB' => ['geometrycollection', "\x01", '0x01'];
    yield 'vector' => ['vector', "\x01", '0x01'];
  }

  public function testRows(): void {
    $table = new Table('me`mber', '', [new Column('id', ColumnType::Number), new Column('total', ColumnType::Number, TRUE), new Column('na`me', ColumnType::Text)]);
    $expected = <<<'SQL'
      LOCK TABLES `me``mber` WRITE;
      ALTER TABLE `me``mber` DISABLE KEYS;
      INSERT INTO `me``mber` (`id`, `na``me`) VALUES (1,'one'),(2,NULL);
      ALTER TABLE `me``mber` ENABLE KEYS;
      UNLOCK TABLES;


      SQL;

    $this->assertSame($expected, $this->write(static fn(SqlWriter $writer) => $writer->writeRows($table, [['1', 'one'], ['2', NULL]])));
    $this->assertSame('', $this->write(static fn(SqlWriter $writer) => $writer->writeRows($table, [])));
  }

  /**
   * Test the number of rows in each statement.
   *
   * @param list<int> $lengths
   *   The length of the text in each row.
   * @param list<int> $expected
   *   The number of rows in each statement.
   */
  #[DataProvider('dataProviderInsertLength')]
  public function testInsertLength(array $lengths, array $expected): void {
    $table = new Table('member', '', [new Column('note', ColumnType::Text)]);

    $sql = $this->write(static fn(SqlWriter $writer) => $writer->writeRows($table, array_map(static fn(int $length): array => [str_repeat('a', $length)], $lengths)));

    $statements = array_values(preg_grep('/^INSERT /', explode("\n", $sql)) ?: []);
    $this->assertSame($expected, array_map(static fn(string $statement): int => substr_count($statement, "('"), $statements));
  }

  public static function dataProviderInsertLength(): \Iterator {
    yield 'short rows' => [[1, 1, 1], [3]];
    yield 'rows over the length' => [[400_000, 400_000, 400_000], [2, 1]];
    yield 'long row between short ones' => [[1, 2_000_000, 1], [1, 1, 1]];
  }

  #[DataProvider('dataProviderDefiner')]
  public function testDefiner(string $statement, string $expected): void {
    $sql = $this->write(static fn(SqlWriter $writer) => $writer->writeTrigger(new Trigger('member', $statement, 'ANSI_QUOTES', 'utf8mb4_bin')));

    $this->assertSame("SET sql_mode = 'ANSI_QUOTES', collation_connection = 'utf8mb4_bin';\nDELIMITER ;;\n" . $expected . "\n;;\nDELIMITER ;\nSET sql_mode = 'NO_AUTO_VALUE_ON_ZERO';\n\n", $sql);
  }

  public static function dataProviderDefiner(): \Iterator {
    yield 'none' => ['CREATE TRIGGER a', 'CREATE TRIGGER a'];
    yield 'user' => ['CREATE DEFINER=`root`@`%` TRIGGER a', 'CREATE TRIGGER a'];
    yield 'user with a backtick' => ['CREATE DEFINER=`ro``ot`@`local``host` TRIGGER a', 'CREATE TRIGGER a'];
    yield 'user in double quotes' => ['CREATE DEFINER="ro""ot"@"%" TRIGGER a', 'CREATE TRIGGER a'];
    yield 'role' => ['CREATE DEFINER=`editor` TRIGGER a', 'CREATE TRIGGER a'];
    yield 'MariaDB replacement' => ['CREATE OR REPLACE DEFINER=`root`@`%` TRIGGER a', 'CREATE OR REPLACE TRIGGER a'];
    yield 'view' => ['CREATE ALGORITHM=UNDEFINED DEFINER=`root`@`%` SQL SECURITY INVOKER VIEW a', 'CREATE ALGORITHM=UNDEFINED SQL SECURITY INVOKER VIEW a'];
    yield 'text in the body' => ["CREATE TRIGGER a SET @a = 'CREATE DEFINER=`root`@`%` '", "CREATE TRIGGER a SET @a = 'CREATE DEFINER=`root`@`%` '"];
  }

  public function testViews(): void {
    $views = [new View('a', 'CREATE VIEW `a` AS select `b`.`id` AS `id` from `b`', 'utf8mb4_bin', ['id']), new View('b', 'CREATE VIEW `b` AS select 1 AS `id`,2 AS `co``de`', 'utf8mb4_general_ci', ['id', 'co`de'])];
    $expected = <<<'SQL'
      CREATE VIEW `b` AS SELECT 1 AS `id`, 1 AS `co``de`;
      CREATE VIEW `a` AS SELECT 1 AS `id`;

      DROP VIEW `b`;
      SET collation_connection = 'utf8mb4_general_ci';
      CREATE VIEW `b` AS select 1 AS `id`,2 AS `co``de`;

      DROP VIEW `a`;
      SET collation_connection = 'utf8mb4_bin';
      CREATE VIEW `a` AS select `b`.`id` AS `id` from `b`;


      SQL;

    $this->assertSame($expected, $this->write(static fn(SqlWriter $writer) => $writer->writeViews($views)));
  }

  /**
   * Test the order of views.
   *
   * @param array<string, string> $statements
   *   The statements of the views, keyed by name.
   * @param list<string> $expected
   *   The names in the order of the dump.
   */
  #[DataProvider('dataProviderViewOrder')]
  public function testViewOrder(array $statements, array $expected): void {
    $views = array_map(static fn(string $name, string $statement): View => new View($name, $statement, 'utf8mb4_bin', ['id']), array_keys($statements), $statements);

    preg_match_all('/^DROP VIEW `(\w+)`;$/m', $this->write(static fn(SqlWriter $writer) => $writer->writeViews($views)), $matches);

    $this->assertSame($expected, $matches[1]);
  }

  public static function dataProviderViewOrder(): \Iterator {
    yield 'independent' => [['a' => 'select 1', 'b' => 'select 2'], ['a', 'b']];
    yield 'chain' => [['a' => 'select `b`.`id` AS `id` from `b`', 'b' => 'select `c`.`id` AS `id` from `c`', 'c' => 'select 1'], ['c', 'b', 'a']];
    yield 'join' => [['a' => 'select 1 from (`b` join `c`)', 'b' => 'select 1 from `c`', 'c' => 'select 1'], ['c', 'b', 'a']];
    yield 'column with the name of another view' => [['a' => 'select `z`.`id` AS `id` from `z`', 'z' => 'select `t`.`a` AS `a` from `t`'], ['z', 'a']];
    yield 'column with the name of a later view' => [['a' => 'select `t`.`z` AS `z` from `t`', 'z' => 'select `a`.`z` AS `id` from `a`'], ['a', 'z']];
    yield 'views that seem to use each other' => [['a' => 'select 1 from `b`', 'b' => 'select 1 from `a`'], ['b', 'a']];
  }

  public function testHeaderAndFooter(): void {
    $header = $this->write(static fn(SqlWriter $writer) => $writer->writeHeader());
    $footer = $this->write(static fn(SqlWriter $writer) => $writer->writeFooter());

    $this->assertStringStartsWith("-- Sanitizer database dump\n", $header);
    $this->assertStringContainsString("\nSET NAMES utf8mb4;\nSET time_zone = '+00:00', sql_mode = 'NO_AUTO_VALUE_ON_ZERO', sql_notes = 0, unique_checks = 0, foreign_key_checks = 0, autocommit = 0;\n", $header);
    $this->assertStringStartsWith("COMMIT;\n", $footer);
    $this->assertMatchesRegularExpression('/\n-- Dump completed on: [^\n]+\n$/D', $footer);

    // Every variable that the dump changes gets its old value back.
    preg_match_all('/@(old_\w+) = /', $header, $saved);
    preg_match_all('/ = @(old_\w+)/', $footer, $restored);
    $this->assertCount(9, $saved[1]);
    $this->assertSame($saved[1], $restored[1]);
  }

  public function testTable(): void {
    $this->assertSame("CREATE TABLE `a` (`id` int);\n\n", $this->write(static fn(SqlWriter $writer) => $writer->writeTable(new Table('a', 'CREATE TABLE `a` (`id` int)', []))));
  }

  public function testIncompleteWrite(): void {
    [$reader, $stream] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0) ?: [NULL, NULL];
    $this->assertIsResource($reader);
    $this->assertIsResource($stream);
    stream_set_blocking($stream, FALSE);

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage('Writing the dump failed.');

    (new SqlWriter($stream, strval(...)))->writeTable(new Table('a', str_repeat('a', 10_000_000), []));
  }

  /**
   * Get the SQL that a writer writes.
   *
   * @param \Closure(\DrevOps\Sanitizer\Database\Dump\SqlWriter): void $write
   *   Uses the writer.
   */
  protected function write(\Closure $write): string {
    $stream = fopen('php://memory', 'w+b');
    $this->assertIsResource($stream);
    $write(new SqlWriter($stream, static fn(string $value): string => "'" . addslashes($value) . "'"));

    return (string) stream_get_contents($stream, -1, 0);
  }

}
