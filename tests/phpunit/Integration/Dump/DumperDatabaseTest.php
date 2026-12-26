<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration\Dump;

use AlexSkrypnyk\File\File;
use DrevOps\Sanitizer\Database\Dump\Column;
use DrevOps\Sanitizer\Database\Dump\Connection;
use DrevOps\Sanitizer\Database\Dump\Dumper;
use DrevOps\Sanitizer\Database\Dump\ForeignKey;
use DrevOps\Sanitizer\Database\Dump\Plan;
use DrevOps\Sanitizer\Database\Dump\RowReader;
use DrevOps\Sanitizer\Database\Dump\RowTransformer;
use DrevOps\Sanitizer\Database\Dump\Schema;
use DrevOps\Sanitizer\Database\Dump\SqlWriter;
use DrevOps\Sanitizer\Database\Dump\Table;
use DrevOps\Sanitizer\Database\Dump\TableMode;
use DrevOps\Sanitizer\Database\DumpTarget;
use DrevOps\Sanitizer\Database\ExportException;
use DrevOps\Sanitizer\Tests\Integration\FaithfulTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Integration test for the streaming export with a real database.
 */
#[CoversClass(Connection::class)]
#[CoversClass(Dumper::class)]
#[CoversClass(Plan::class)]
#[CoversClass(RowReader::class)]
#[CoversClass(Schema::class)]
#[CoversClass(SqlWriter::class)]
#[Group('database')]
final class DumperDatabaseTest extends FaithfulTestCase {

  public function testUnusualStructures(): void {
    $this->databaseAdmin->exec(sprintf("GRANT TRIGGER ON `%s`.* TO '%s'@'%%'", $this->databaseSource, $this->databaseUser));
    $this->databaseExecute($this->databaseSource, <<<'SQL'
      SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO';
      SET NAMES utf8mb4 COLLATE utf8mb4_bin;
      CREATE TABLE collection (id INT PRIMARY KEY, shapes GEOMETRYCOLLECTION);
      INSERT INTO collection VALUES (1, ST_GeomFromText('GEOMETRYCOLLECTION(POINT(1 1))'));
      CREATE TABLE no_transaction (id INT PRIMARY KEY, note VARCHAR(20), KEY (note)) ENGINE=MyISAM;
      INSERT INTO no_transaction VALUES (1, 'one'), (2, 'two');
      CREATE TABLE `back``tick
      DROP TABLE collection; --` (id INT PRIMARY KEY, `a``b` INT);
      INSERT INTO `back``tick
      DROP TABLE collection; --` VALUES (1, 2);
      CREATE TABLE `123` (`456` INT PRIMARY KEY);
      INSERT INTO `123` VALUES (789);
      CREATE TABLE all_bytes (id INT PRIMARY KEY, ascii_text VARCHAR(255) CHARACTER SET utf8mb4, bytes VARBINARY(255));
      CREATE VIEW compared AS SELECT id, note = 'ONE' AS is_one FROM no_transaction;
      SQL);
    $this->databaseExecute($this->databaseSource, sprintf('INSERT INTO all_bytes VALUES (1, 0x%s, 0x%s)', bin2hex(implode('', array_map(chr(...), range(0, 127)))), bin2hex(implode('', array_map(chr(...), range(1, 255))))));
    $this->databaseExecute($this->databaseSource, 'CREATE TRIGGER z_first BEFORE INSERT ON collection FOR EACH ROW SET @order = 1');
    $this->databaseExecute($this->databaseSource, 'CREATE TRIGGER a_second BEFORE INSERT ON collection FOR EACH ROW SET @order = @order + 1 -- comment');
    $this->databaseExecute($this->databaseSource, "SET SESSION sql_mode = 'ANSI_QUOTES'");
    $this->databaseExecute($this->databaseSource, 'CREATE TRIGGER quoted AFTER INSERT ON collection FOR EACH ROW SET @order = @order + 1');
    $this->databaseExecute($this->databaseSource, 'SET SESSION sql_mode = DEFAULT, collation_connection = DEFAULT');
    $original = $this->getContent($this->databaseSource);
    $collations = 'SELECT TRIGGER_NAME AS name, COLLATION_CONNECTION AS collation FROM INFORMATION_SCHEMA.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() UNION SELECT TABLE_NAME, COLLATION_CONNECTION FROM INFORMATION_SCHEMA.VIEWS WHERE TABLE_SCHEMA = DATABASE() ORDER BY name';

    $dump = $this->exportCopy();
    $this->databaseLoad($this->databaseTarget, $dump);

    $this->assertStringNotContainsStringIgnoringCase('DEFINER=', $dump);
    $this->assertSame($original, $this->getContent($this->databaseTarget));
    $this->assertSame($this->databaseFetch($this->databaseSource, $collations), $this->databaseFetch($this->databaseTarget, $collations));
    $this->assertSame(['utf8mb4_bin'], array_values(array_unique(array_column($this->databaseFetch($this->databaseTarget, $collations), 'collation'))));
  }

  public function testViewsOfViews(): void {
    $this->databaseExecute($this->databaseSource, <<<'SQL'
      CREATE TABLE member (id INT PRIMARY KEY, a_checked INT);
      INSERT INTO member VALUES (1, 2);
      CREATE VIEW z_base AS SELECT id, a_checked FROM member;
      CREATE VIEW m_middle AS SELECT id, a_checked FROM z_base WHERE id > 0 WITH CASCADED CHECK OPTION;
      CREATE VIEW a_checked AS SELECT id FROM m_middle WHERE id < 9 WITH LOCAL CHECK OPTION;
      SQL);
    $original = $this->getContent($this->databaseSource);

    $this->databaseLoad($this->databaseTarget, $this->exportCopy());

    $this->assertSame($original, $this->getContent($this->databaseTarget));
  }

  public function testLiteralsOfOtherCharacterSet(): void {
    $this->databaseAdmin->exec(sprintf("GRANT TRIGGER ON `%s`.* TO '%s'@'%%'", $this->databaseSource, $this->databaseUser));
    $this->databaseExecute($this->databaseSource, 'CREATE TABLE member (id INT PRIMARY KEY, note VARCHAR(20)) CHARACTER SET utf8mb4');
    $this->databaseExecute($this->databaseSource, 'SET NAMES latin1');
    $this->databaseExecute($this->databaseSource, "CREATE VIEW labels AS SELECT 'caf\xE9' AS label");
    $this->databaseExecute($this->databaseSource, "CREATE TRIGGER member_insert BEFORE INSERT ON member FOR EACH ROW SET NEW.note = 'caf\xE9'");
    $this->databaseExecute($this->databaseSource, 'SET NAMES utf8mb4');

    $this->databaseLoad($this->databaseTarget, $this->exportCopy());

    foreach ([$this->databaseSource, $this->databaseTarget] as $database) {
      $this->databaseExecute($database, 'INSERT INTO member (id) VALUES (1)');
      $this->assertSame([['label' => 'café']], $this->databaseFetch($database, 'SELECT label FROM labels'));
      $this->assertSame([['note' => 'café']], $this->databaseFetch($database, 'SELECT note FROM member'));
    }
  }

  public function testSchema(): void {
    $this->databaseExecute($this->databaseSource, <<<'SQL'
      CREATE TABLE parent (id INT, code INT, PRIMARY KEY (id, code));
      CREATE TABLE child (id INT PRIMARY KEY, parent_id INT, parent_code INT, child_id INT, total INT AS (id + 1) VIRTUAL, CONSTRAINT child_parent FOREIGN KEY (parent_id, parent_code) REFERENCES parent (id, code), CONSTRAINT child_child FOREIGN KEY (child_id) REFERENCES child (id));
      SQL);

    $schema = Schema::read($this->connect());

    $this->assertSame(['child', 'parent'], array_column($schema->tables, 'name'));
    $this->assertSame(['id', 'parent_id', 'parent_code', 'child_id'], array_map(static fn(Column $column): string => $column->name, $schema->tables[0]->columns));
    $this->assertEquals([new ForeignKey('child_child', 'child', ['child_id' => 'id']), new ForeignKey('child_parent', 'parent', ['parent_id' => 'id', 'parent_code' => 'code'])], $schema->tables[0]->foreignKeys);
    $this->assertSame([], $schema->tables[1]->foreignKeys);
  }

  public function testTableModes(): void {
    $this->databaseAdmin->exec(sprintf("GRANT TRIGGER ON `%s`.* TO '%s'@'%%'", $this->databaseSource, $this->databaseUser));
    $this->databaseExecute($this->databaseSource, <<<'SQL'
      CREATE TABLE copied (id INT PRIMARY KEY);
      CREATE TABLE emptied LIKE copied;
      CREATE TABLE excluded LIKE copied;
      INSERT INTO copied VALUES (1);
      INSERT INTO emptied VALUES (1);
      INSERT INTO excluded VALUES (1);
      CREATE VIEW excluded_view AS SELECT id FROM excluded;
      SQL);
    $this->databaseExecute($this->databaseSource, 'CREATE TRIGGER excluded_insert BEFORE INSERT ON excluded FOR EACH ROW SET @a = 1');

    $dump = $this->dump($this->connect(), modes: ['emptied' => TableMode::Structure, 'excluded' => TableMode::Exclude, 'excluded_view' => TableMode::Exclude]);

    $this->assertStringNotContainsString('excluded', $dump);
    $this->databaseLoad($this->databaseTarget, $dump);
    $this->assertSame([['id' => 1]], $this->databaseFetch($this->databaseTarget, 'SELECT * FROM copied'));
    $this->assertSame([], $this->databaseFetch($this->databaseTarget, 'SELECT * FROM emptied'));
  }

  public function testTransformer(): void {
    $this->databaseExecute($this->databaseSource, "CREATE TABLE member (id INT PRIMARY KEY, name VARCHAR(50), picture BLOB); INSERT INTO member VALUES (1, 'Name', 0x00FF), (2, NULL, NULL)");
    $transformer = new class() extends RowTransformer {

      /**
       * The rows that the transformer got.
       */
      public array $rows = [];

      /**
       * {@inheritdoc}
       */
      public function transform(Table $table, array $row): array {
        $this->rows[$table->name][] = $row;

        return [$row[0], "it's " . $row[0], $row[2] === NULL ? NULL : 'new'];
      }

    };

    $this->databaseLoad($this->databaseTarget, $this->dump($this->connect(), $transformer));

    $this->assertSame(['member' => [['1', 'Name', "\x00\xFF"], ['2', NULL, NULL]]], $transformer->rows);
    $this->assertSame([['id' => 1, 'name' => "it's 1", 'picture' => 'new'], ['id' => 2, 'name' => "it's 2", 'picture' => NULL]], $this->databaseFetch($this->databaseTarget, 'SELECT * FROM member'));
  }

  public function testSnapshot(): void {
    $this->databaseExecute($this->databaseSource, 'CREATE TABLE first (id INT PRIMARY KEY); CREATE TABLE second (id INT PRIMARY KEY); INSERT INTO first VALUES (1), (2); INSERT INTO second VALUES (1)');
    $connection = $this->connect();
    $this->databaseExecute($this->databaseSource, 'INSERT INTO second VALUES (2)');
    [$first, $second] = Schema::read($connection)->tables;
    $reader = new RowReader($connection);

    $this->assertSame([['1'], ['2']], iterator_to_array($reader->read($first)));

    // The export has read this table, so the site can change it.
    $this->databaseExecute($this->databaseSource, 'SET SESSION lock_wait_timeout = 1');
    $this->databaseExecute($this->databaseSource, 'TRUNCATE TABLE first');
    $this->assertSame([['1']], iterator_to_array($reader->read($second)));
  }

  public function testReadOnlyTransaction(): void {
    $this->databaseExecute($this->databaseSource, 'CREATE TABLE member (id INT PRIMARY KEY)');
    $this->databaseAdmin->exec(sprintf("GRANT ALL ON `%s`.* TO '%s'@'%%'", $this->databaseSource, $this->databaseUser));

    $this->expectException(\PDOException::class);
    $this->expectExceptionMessage('READ ONLY transaction');

    $this->connect()->execute('INSERT INTO member VALUES (1)');
  }

  public function testFlatMemory(): void {
    $this->databaseExecute($this->databaseSource, "CREATE TABLE row_source (id INT PRIMARY KEY AUTO_INCREMENT, note VARCHAR(100)); INSERT INTO row_source (note) VALUES (REPEAT('note', 20))");

    // The smaller table already fills more than 1 "INSERT" statement.
    for ($rows = 1; $rows < 32768; $rows *= 2) {
      $this->databaseExecute($this->databaseSource, 'INSERT INTO row_source (note) SELECT note FROM row_source');
    }

    $this->databaseExecute($this->databaseSource, 'CREATE TABLE large AS SELECT a.id, a.note FROM row_source a JOIN (SELECT id FROM row_source LIMIT 64) b');
    $this->assertGreaterThan(2_000_000, $this->databaseFetch($this->databaseSource, 'SELECT COUNT(*) AS number FROM large')[0]['number']);

    $peaks = [];

    foreach (['row_source' => 'large', 'large' => 'row_source'] as $table => $excluded) {
      $connection = $this->connect();
      $plan = new Plan(Schema::read($connection), [$excluded => TableMode::Exclude]);
      gc_collect_cycles();
      memory_reset_peak_usage();
      $usage = memory_get_usage();
      (new Dumper($connection))->dump($plan, new DumpTarget('/dev/null'));
      $peaks[$table] = memory_get_peak_usage() - $usage;
    }

    $this->assertLessThan(8_000_000, $peaks['large']);
    $this->assertEqualsWithDelta($peaks['row_source'], $peaks['large'], 500_000);
  }

  #[DataProvider('dataProviderInterruptedRead')]
  public function testInterruptedRead(string $kill): void {
    $this->databaseExecute($this->databaseSource, 'CREATE TABLE member (id INT PRIMARY KEY, note LONGTEXT); INSERT INTO member VALUES (1, REPEAT("a", 1000000))');

    for ($id = 1; $id < 32; $id *= 2) {
      $this->databaseExecute($this->databaseSource, sprintf('INSERT INTO member SELECT id + %d, note FROM member', $id));
    }

    $connection = $this->connect();
    $connection_id = $connection->fetchAll('SELECT CONNECTION_ID() AS id')[0]['id'];
    $admin = $this->databaseAdmin;
    $transformer = new class(static fn(): int|false => $admin->exec(sprintf('%s %s', $kill, $connection_id))) extends RowTransformer {

      public function __construct(protected ?\Closure $interrupt) {}

      /**
       * {@inheritdoc}
       */
      public function transform(Table $table, array $row): array {
        if ($this->interrupt instanceof \Closure) {
          ($this->interrupt)();
          $this->interrupt = NULL;
        }

        return $row;
      }

    };

    $this->assertFailedDump(fn(string $file): string => $this->dump($connection, $transformer, $file), '');
  }

  public static function dataProviderInterruptedRead(): \Iterator {
    yield 'query' => ['KILL QUERY'];
    yield 'connection' => ['KILL CONNECTION'];
  }

  public function testFullDisk(): void {
    if (!file_exists('/dev/full')) {
      $this->markTestSkipped('The system has no /dev/full device.');
    }

    $this->expectException(ExportException::class);
    $this->expectExceptionMessage('No space left on device');

    $connection = $this->connect();
    (new Dumper($connection))->dump(new Plan(Schema::read($connection)), new DumpTarget('/dev/full'));
  }

  public function testMissingViewSource(): void {
    $this->databaseExecute($this->databaseSource, 'CREATE TABLE gone (id INT); CREATE VIEW broken AS SELECT id FROM gone; DROP TABLE gone');

    $this->expectException(ExportException::class);
    $this->expectExceptionMessage('The server shows no columns for "broken".');

    Schema::read($this->connect());
  }

  #[DataProvider('dataProviderFailedConnection')]
  public function testFailedConnection(array $values, string $expected_error): void {
    try {
      $this->connect($values);
      $this->fail('The connection was opened.');
    }
    catch (ExportException $exception) {
      $this->assertStringContainsString($expected_error, $exception->getMessage());
      $this->assertStringNotContainsString('wrong-password', (string) $exception);
      $this->assertStringNotContainsString($this->databasePassword, (string) $exception);
    }
  }

  public static function dataProviderFailedConnection(): \Iterator {
    yield 'wrong password' => [['password' => 'wrong-password'], 'Access denied for user'];
    yield 'unknown database' => [['name' => 'sanitizer;missing'], 'sanitizer;missing'];
    yield 'unknown host' => [['host' => 'wrong.invalid'], 'wrong.invalid'];
    yield 'no database' => [['name' => ''], 'The database connection has no database name.'];
  }

  /**
   * Assert that a dump fails and leaves an existing file unchanged.
   *
   * @param \Closure(string): mixed $dump
   *   Writes the dump to the file in its argument.
   * @param string $expected_error
   *   A part of the message.
   */
  protected function assertFailedDump(\Closure $dump, string $expected_error): void {
    File::mkdir(self::$sut . '/dumps');
    $file = self::$sut . '/dumps/dump.sql';
    File::dump($file, 'existing');

    try {
      $dump($file);
      $this->fail('The dump was complete.');
    }
    catch (ExportException $exception) {
      $this->assertNotSame('', $exception->getMessage());
      $this->assertStringContainsString($expected_error, $exception->getMessage());
    }

    $this->assertSame('existing', File::read($file));
    $this->assertSame(['dump.sql'], array_values(array_diff(scandir(self::$sut . '/dumps') ?: [], ['.', '..'])));
  }

  /**
   * {@inheritdoc}
   */
  protected function exportCopy(?string $file = NULL): string {
    return $this->dump($this->connect(), file: $file);
  }

  /**
   * {@inheritdoc}
   */
  protected function assertDump(string $dump): void {
    $this->assertStringStartsWith("-- Sanitizer database dump\n", $dump);
    $this->assertMatchesRegularExpression('/\n-- Dump completed on: [^\n]+\n$/D', $dump);
  }

  /**
   * Write a dump of the source database and check that it is complete.
   */
  protected function dump(Connection $connection, RowTransformer $transformer = new RowTransformer(), ?string $file = NULL, array $modes = []): string {
    $file ??= self::$sut . '/dump-of-test.sql';
    (new Dumper($connection, $transformer))->dump(new Plan(Schema::read($connection), $modes), new DumpTarget($file));
    $dump = File::read($file);
    $this->assertDump($dump);

    return $dump;
  }

  /**
   * Connect as the user that can only read.
   *
   * @param array<string, string> $values
   *   Values that replace the ones of the source database.
   */
  protected function connect(array $values = []): Connection {
    return new Connection($values + ['host' => $this->databaseHost, 'port' => $this->databasePort, 'user' => $this->databaseUser, 'password' => $this->databasePassword, 'name' => $this->databaseSource]);
  }

}
