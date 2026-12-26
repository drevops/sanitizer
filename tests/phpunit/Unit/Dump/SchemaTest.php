<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Unit\Dump;

use AlexSkrypnyk\PhpunitHelpers\UnitTestCase;
use DrevOps\Sanitizer\Database\Dump\Column;
use DrevOps\Sanitizer\Database\Dump\ColumnType;
use DrevOps\Sanitizer\Database\Dump\Connection;
use DrevOps\Sanitizer\Database\Dump\ForeignKey;
use DrevOps\Sanitizer\Database\Dump\Schema;
use DrevOps\Sanitizer\Database\Dump\Table;
use DrevOps\Sanitizer\Database\Dump\Trigger;
use DrevOps\Sanitizer\Database\Dump\View;
use DrevOps\Sanitizer\Database\ExportException;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Unit test for reading the structure of a database.
 */
#[CoversClass(Schema::class)]
#[CoversClass(ForeignKey::class)]
#[CoversClass(Table::class)]
final class SchemaTest extends UnitTestCase {

  public function testRead(): void {
    $schema = Schema::read($this->createConnection([
      'INFORMATION_SCHEMA.COLUMNS' => [
        ['table_name' => '123', 'name' => 'id', 'type' => 'INT', 'definition' => 'int unsigned', 'nullable' => 'NO', 'max_length' => NULL, 'collation' => NULL, 'is_generated' => '0'],
        ['table_name' => '123', 'name' => 'total', 'type' => 'int', 'definition' => 'int', 'nullable' => 'YES', 'max_length' => NULL, 'collation' => NULL, 'is_generated' => '1'],
        ['table_name' => '123', 'name' => '456', 'type' => 'longblob', 'definition' => 'longblob', 'nullable' => 'YES', 'max_length' => '4294967295', 'collation' => NULL, 'is_generated' => '0'],
        ['table_name' => 'names', 'name' => 'name', 'type' => 'varchar', 'definition' => 'varchar(9)', 'nullable' => 'YES', 'max_length' => '9', 'collation' => 'utf8mb4_bin', 'is_generated' => '0'],
      ],
      'INFORMATION_SCHEMA.KEY_COLUMN_USAGE' => [
        ['table_name' => '123', 'name' => 'first', 'column_name' => 'id', 'referenced_table' => 'other', 'referenced_column' => 'a'],
        ['table_name' => '123', 'name' => 'first', 'column_name' => '456', 'referenced_table' => 'other', 'referenced_column' => 'b'],
        ['table_name' => '123', 'name' => 'second', 'column_name' => 'id', 'referenced_table' => '123', 'referenced_column' => 'id'],
      ],
      'INFORMATION_SCHEMA.TABLES' => [['name' => '123', 'type' => 'BASE TABLE'], ['name' => 'names', 'type' => 'VIEW']],
      'INFORMATION_SCHEMA.TRIGGERS' => [['name' => 'ins`ert', 'table_name' => '123']],
      'SHOW CREATE TABLE `123`' => [['Table' => '123', 'Create Table' => 'CREATE TABLE `123`']],
      'SHOW CREATE VIEW `names`' => [['View' => 'names', 'Create View' => 'CREATE VIEW `names`', 'collation_connection' => 'utf8mb4_bin']],
      'SHOW CREATE TRIGGER `ins``ert`' => [['Trigger' => 'ins`ert', 'SQL Original Statement' => 'CREATE TRIGGER', 'sql_mode' => 'ANSI_QUOTES', 'collation_connection' => 'utf8mb4_bin']],
    ]));

    $foreign_keys = [new ForeignKey('first', 'other', ['id' => 'a', '456' => 'b']), new ForeignKey('second', '123', ['id' => 'id'])];
    $this->assertEquals([new Table('123', 'CREATE TABLE `123`', [new Column('id', 'int', 'int unsigned', FALSE), new Column('total', 'int', 'int', TRUE, TRUE), new Column('456', 'longblob', 'longblob', TRUE, FALSE, 4294967295)], $foreign_keys)], $schema->tables);
    $this->assertSame([ColumnType::Number, ColumnType::Binary], array_column($schema->tables[0]->columns, 'type'));
    $this->assertEquals([new View('names', 'CREATE VIEW `names`', 'utf8mb4_bin', ['name'])], $schema->views);
    $this->assertEquals([new Trigger('123', 'CREATE TRIGGER', 'ANSI_QUOTES', 'utf8mb4_bin')], $schema->triggers);
  }

  public function testEmptyDatabase(): void {
    $schema = Schema::read($this->createConnection([]));

    $this->assertSame([[], [], []], [$schema->tables, $schema->views, $schema->triggers]);
  }

  public function testViewWithoutColumns(): void {
    $this->expectException(ExportException::class);
    $this->expectExceptionMessage('The server shows no columns for "broken". If it is a view, check that everything it uses exists.');

    Schema::read($this->createConnection(['INFORMATION_SCHEMA.TABLES' => [['name' => 'broken', 'type' => 'VIEW']]]));
  }

  /**
   * Create a connection that returns prepared rows.
   *
   * @param array<string, list<array<string, string|null>>> $results
   *   The rows, keyed by a part of the query. Any other query has no rows.
   */
  protected function createConnection(array $results): Connection {
    $connection = $this->createStub(Connection::class);
    $connection->method('fetchAll')->willReturnCallback(static fn(string $sql): array => array_find($results, static fn(array $rows, string $part): bool => str_contains($sql, $part)) ?? []);

    return $connection;
  }

}
