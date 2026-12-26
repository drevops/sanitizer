<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration\Dump;

use AlexSkrypnyk\File\File;
use DrevOps\Sanitizer\Database\Dump\Column;
use DrevOps\Sanitizer\Database\Dump\Connection;
use DrevOps\Sanitizer\Database\Dump\Dumper;
use DrevOps\Sanitizer\Database\Dump\Plan;
use DrevOps\Sanitizer\Database\Dump\RowReader;
use DrevOps\Sanitizer\Database\Dump\Schema;
use DrevOps\Sanitizer\Database\Dump\Table;
use DrevOps\Sanitizer\Database\Dump\TableMode;
use DrevOps\Sanitizer\Database\Dump\Trigger;
use DrevOps\Sanitizer\Database\Dump\View;
use DrevOps\Sanitizer\Database\DumpTarget;
use DrevOps\Sanitizer\Database\ExportException;
use DrevOps\Sanitizer\Tests\Integration\IntegrationTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Integration test for writing a dump to a file, without a server.
 */
#[CoversClass(Dumper::class)]
#[CoversClass(RowReader::class)]
#[CoversClass(Connection::class)]
final class DumperTest extends IntegrationTestCase {

  public function testOrder(): void {
    $file = self::$sut . '/dump.sql';
    $queries = [];

    (new Dumper($this->createConnection([['1'], ['2']], $queries)))->dump($this->createPlan(), new DumpTarget($file));

    $dump = File::read($file);
    $positions = array_map(static fn(string $part): int|false => strpos($dump, $part), ['-- Sanitizer database dump', 'CREATE TABLE `empty`', 'CREATE TABLE `log`', 'INSERT INTO `log` (`id`) VALUES (1),(2);', 'CREATE TRIGGER', 'CREATE VIEW `ids` AS select', '-- Dump completed on: ']);
    $sorted = $positions;
    sort($sorted);
    $this->assertNotContains(FALSE, $positions);
    $this->assertSame($sorted, $positions);
    $this->assertStringNotContainsString('INSERT INTO `empty`', $dump);
    $this->assertSame(['SAVEPOINT before_table', 'SELECT `id` FROM `log`', 'ROLLBACK TO SAVEPOINT before_table'], $queries);
  }

  public function testFailedRead(): void {
    $file = self::$sut . '/dump.sql';
    File::dump($file, 'existing');
    $queries = [];
    $rows = (static function (): \Generator {
      yield ['1'];

      throw new \PDOException("The connection\e[2J is lost.");
    })();

    try {
      (new Dumper($this->createConnection($rows, $queries)))->dump($this->createPlan(), new DumpTarget($file));
      $this->fail('The dump was complete.');
    }
    catch (ExportException $exception) {
      $this->assertSame('The connection\x1B[2J is lost.', $exception->getMessage());
    }

    $this->assertSame('existing', File::read($file));
    $this->assertSame([], glob(self::$sut . '/.sanitizer-*.tmp'));
  }

  public function testFailedCondition(): void {
    $exception = new \PDOException('Invalid value: "real-secret"');
    $exception->errorInfo = ['HY000', 3141, 'Invalid value: "real-secret"'];
    $connection = $this->createStub(Connection::class);
    $connection->method('stream')->willThrowException($exception);
    $reader = new RowReader($connection);
    $table = new Table('log', '', [new Column('id', 'int')]);

    try {
      iterator_to_array($reader->read($table, 'id > 1'));
      $this->fail('The rows were read.');
    }
    catch (ExportException $exception) {
      $this->assertStringNotContainsString('real-secret', (string) $exception);
      $this->assertSame('Reading the table "log" with its "where" failed with the server error 3141.', $exception->getMessage());
    }
  }

  public function testDeprecationIsIgnored(): void {
    $queries = [];
    $rows = (static function (): \Generator {
      $message = 'Deprecated.';
      @trigger_error($message, E_USER_DEPRECATED);

      yield ['1'];
    })();

    (new Dumper($this->createConnection($rows, $queries)))->dump($this->createPlan(), new DumpTarget(self::$sut . '/dump.sql'));

    $this->assertStringContainsString('INSERT INTO `log` (`id`) VALUES (1);', File::read(self::$sut . '/dump.sql'));
  }

  #[DataProvider('dataProviderFailedConnection')]
  public function testFailedConnection(array $values, string $expected_error): void {
    try {
      new Connection($values);
      $this->fail('The connection was opened.');
    }
    catch (ExportException $exception) {
      $this->assertStringContainsString($expected_error, $exception->getMessage());
      $this->assertStringNotContainsString('secret-password', (string) $exception);
    }
  }

  public static function dataProviderFailedConnection(): \Iterator {
    yield 'no database' => [['host' => '127.0.0.1', 'password' => 'secret-password'], 'The database connection has no database name.'];
    yield 'closed port' => [['host' => '127.0.0.1', 'port' => 1, 'name' => 'site', 'user' => 'reader', 'password' => 'secret-password'], 'Connection refused'];
  }

  /**
   * Create a plan with a table without rows, a table, a trigger and a view.
   */
  protected function createPlan(): Plan {
    $columns = [new Column('id', 'int')];

    return new Plan(new Schema(
      [new Table('empty', 'CREATE TABLE `empty`', $columns), new Table('log', 'CREATE TABLE `log`', $columns)],
      [new View('ids', 'CREATE VIEW `ids` AS select `log`.`id` AS `id` from `log`', 'utf8mb4_bin', ['id'])],
      [new Trigger('log', 'CREATE TRIGGER', '', 'utf8mb4_bin')],
    ), ['empty' => TableMode::Structure]);
  }

  /**
   * Create a connection that returns prepared rows for every table.
   *
   * @param iterable<list<string|null>> $rows
   *   The rows.
   * @param list<string> $queries
   *   Gets the queries that run.
   */
  protected function createConnection(iterable $rows, array &$queries): Connection {
    $statement = $this->createStub(\PDOStatement::class);
    $statement->method('getIterator')->willReturn(is_array($rows) ? new \ArrayIterator($rows) : $rows);
    $connection = $this->createStub(Connection::class);
    $connection->method('getQuote')->willReturn(static fn(string $value): string => "'" . addslashes($value) . "'");
    $connection->method('execute')->willReturnCallback(static function (string $sql) use (&$queries): void {
      $queries[] = $sql;
    });
    $connection->method('stream')->willReturnCallback(static function (string $sql) use (&$queries, $statement): \PDOStatement {
      $queries[] = $sql;

      return $statement;
    });

    return $connection;
  }

}
