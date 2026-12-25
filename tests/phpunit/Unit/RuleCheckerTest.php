<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Unit;

use AlexSkrypnyk\PhpunitHelpers\Traits\ReflectionTrait;
use AlexSkrypnyk\PhpunitHelpers\UnitTestCase;
use Doctrine\DBAL\Connection;
use DrevOps\Sanitizer\Config\ConfigException;
use DrevOps\Sanitizer\Database\RuleChecker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Smile\GdprDump\Config\Config;
use Smile\GdprDump\Database\Metadata\MetadataInterface;

/**
 * Unit test for the RuleChecker class.
 */
#[CoversClass(RuleChecker::class)]
final class RuleCheckerTest extends UnitTestCase {

  use ReflectionTrait;

  protected const array SET_NULL = ['converter' => 'setNull'];

  protected const array DISABLED = ['converter' => 'setNull', 'disabled' => TRUE];

  #[DataProvider('dataProviderPresetTable')]
  public function testPresetTable(array $tables, ?string $preset, ?string $expected_error): void {
    $this->assertCheck('checkPresetTable', [$tables, $preset], $expected_error);
  }

  public static function dataProviderPresetTable(): \Iterator {
    yield 'no preset' => [['customer'], NULL, NULL];
    yield 'matching database' => [['node', 'users_field_data'], 'drupal', NULL];
    yield 'other database' => [['customer'], 'drupal', 'The database has no "users_field_data" table, so the preset "drupal" does not match it.'];
  }

  #[DataProvider('dataProviderUnmatchedTables')]
  public function testUnmatchedTables(array $config, array $expected): void {
    $this->assertSame($expected, self::callProtectedMethod(new RuleChecker(), 'findUnmatchedTables', [new Config($config), ['customer', 'log_old', '12']]));
  }

  public static function dataProviderUnmatchedTables(): \Iterator {
    yield 'no rules' => [[], []];
    yield 'matching rules' => [['tables' => ['customer' => [], 'log_*' => [], '12' => []], 'tables_whitelist' => ['cust*'], 'tables_blacklist' => ['log_old']], []];
    yield 'unmatched rules' => [
      ['tables' => ['cache_*' => [], 'customer' => [], '20' => []], 'tables_whitelist' => ['other'], 'tables_blacklist' => ['old_*', 'log_*']],
      ['tables: cache_*', 'tables: 20', 'tables_whitelist: other', 'tables_blacklist: old_*'],
    ];
  }

  #[DataProvider('dataProviderColumns')]
  public function testColumns(array $tables, ?string $expected_error): void {
    $metadata = $this->createStub(MetadataInterface::class);
    $metadata->method('getTableNames')->willReturn(['customer', 'customer_address']);
    $metadata->method('getColumnNames')->willReturnMap([['customer', ['id', 'email']], ['customer_address', ['id', 'city']]]);

    $this->assertCheck('checkColumns', [new Config(['tables' => $tables]), $metadata], $expected_error);
  }

  public static function dataProviderColumns(): \Iterator {
    yield 'no converters' => [['customer' => ['truncate' => TRUE]], NULL];
    yield 'existing columns' => [['customer' => ['converters' => ['email' => self::SET_NULL]], 'customer*' => ['converters' => ['id' => self::SET_NULL]]], NULL];
    yield 'disabled converter' => [['customer' => ['converters' => ['mail' => self::DISABLED]]], NULL];
    yield 'missing table' => [['other' => ['converters' => ['mail' => self::SET_NULL]]], NULL];
    yield 'every missing column' => [
      ['customer*' => ['converters' => ['email' => self::SET_NULL, '12' => self::SET_NULL]]],
      "The table \"customer\" uses a converter on an undefined column \"12\".\nThe table \"customer_address\" uses a converter on an undefined column \"email\".\nThe table \"customer_address\" uses a converter on an undefined column \"12\".",
    ];
  }

  #[DataProvider('dataProviderOverlappingPatterns')]
  public function testOverlappingPatterns(array $tables, array $resolved_tables, ?string $expected_error): void {
    $this->assertCheck('checkOverlappingPatterns', [new Config(['tables' => $tables]), new Config(['tables' => $resolved_tables])], $expected_error);
  }

  public static function dataProviderOverlappingPatterns(): \Iterator {
    $email = ['converters' => ['email' => self::SET_NULL]];
    $disabled = ['converters' => ['email' => self::DISABLED]];
    $error = 'The rule for the column "customer.email" under "cust*" is not used';

    yield 'used rule' => [['cust*' => $email], ['customer' => $email], NULL];
    yield 'same column in both patterns' => [['customer' => $email, 'cust*' => $email], ['customer' => $email], NULL];
    yield 'other column in an earlier pattern' => [['customer' => ['converters' => ['id' => self::SET_NULL]], 'cust*' => $email], ['customer' => ['converters' => ['id' => self::SET_NULL]]], $error];
    yield 'disabled rule in an earlier pattern' => [['customer' => $disabled, 'cust*' => $email], ['customer' => $disabled], $error];
    yield 'table without data' => [['customer' => ['truncate' => TRUE] + $disabled, 'cust*' => $email], ['customer' => ['truncate' => TRUE] + $disabled], NULL];
    yield 'disabled rule in a later pattern' => [['customer' => $email, 'cust*' => $disabled], ['customer' => $email], NULL];
  }

  #[DataProvider('dataProviderBinaryColumns')]
  public function testBinaryColumns(bool $is_hex, array $rule, ?string $expected_error): void {
    $connection = $this->createStub(Connection::class);
    $connection->method('fetchAllNumeric')->willReturn([['customer', 'details'], ['log', 'data']]);
    $config = new Config(['dump' => ['hex_blob' => $is_hex], 'tables' => ['customer' => ['converters' => $rule]]]);

    $this->assertCheck('checkBinaryColumns', [$config, $connection], $expected_error);
  }

  public static function dataProviderBinaryColumns(): \Iterator {
    $rule = ['converter' => 'randomizeText'];

    yield 'converter' => [TRUE, ['details' => $rule], 'The rule for the binary column "customer.details" cannot be used'];
    yield 'converter without hexadecimal values' => [FALSE, ['details' => $rule], NULL];
    yield 'converter that ignores the value' => [TRUE, ['details' => self::SET_NULL], NULL];
    yield 'disabled converter' => [TRUE, ['details' => $rule + ['disabled' => TRUE]], NULL];
    yield 'converter of a text column' => [TRUE, ['email' => $rule], NULL];
  }

  #[DataProvider('dataProviderConditions')]
  public function testConditions(array $rule, ?string $expected_error): void {
    $this->assertCheck('checkConditions', [new Config(['tables' => ['customer' => $rule]])], $expected_error);
  }

  public static function dataProviderConditions(): \Iterator {
    $nested = static fn(string $condition): array => ['converters' => ['name' => ['converter' => 'chain', 'parameters' => ['converters' => [['converter' => 'toLower', 'condition' => $condition]]]]]];

    yield 'no conditions' => [['converters' => ['name' => self::SET_NULL]], NULL];
    yield 'valid conditions' => [['skip_conversion_if' => '{{id}} === 5'] + $nested('strlen({{name}}) > 2'), NULL];
    yield 'wrong skip condition' => [['skip_conversion_if' => '({{id}}'], 'The condition "({{id}}" of the table "customer" is not valid: '];
    yield 'wrong nested condition' => [$nested('{{id}} ==='), 'The condition "{{id}} ===" of the table "customer" is not valid: '];
    yield 'wrong condition of a disabled converter' => [['converters' => ['name' => self::DISABLED + ['condition' => '{{id}} ===']]], NULL];
  }

  public function testQueriesArePreparedOnly(): void {
    $prepared = [];
    $pdo = $this->createMock(\PDO::class);
    $pdo->expects($this->once())->method('setAttribute')->with(\PDO::ATTR_EMULATE_PREPARES, FALSE);
    // Only the SQL mode is set. No statement from the rules runs.
    $pdo->expects($this->once())->method('exec')->with($this->stringContains('sql_mode'));
    $pdo->expects($this->never())->method('query');
    $pdo->method('prepare')->willReturnCallback(function (string $sql) use (&$prepared): \PDOStatement {
      $prepared[] = $sql;
      $statement = $this->createMock(\PDOStatement::class);
      $statement->expects($this->never())->method('execute');

      return $statement;
    });

    $this->checkQueries($pdo, ['first' => 'SELECT 1'], ['SET @a = 1'], ['where' => 'id > 1', 'order_by' => 'name desc, id']);

    $this->assertSame(['SELECT 1', 'SET @a = 1', 'SELECT 1 FROM `customer` WHERE (id > 1)', 'SELECT 1 FROM `customer` ORDER BY `name`', 'SELECT 1 FROM `customer` ORDER BY `id`'], $prepared);
  }

  #[DataProvider('dataProviderWrongQueries')]
  public function testWrongQueries(array $variables, array $commands, array $rule, string $expected_error): void {
    $this->expectException(ConfigException::class);
    $this->expectExceptionMessage($expected_error);

    $this->checkQueries($this->createFailingPdo(1054), $variables, $commands, $rule);
  }

  public static function dataProviderWrongQueries(): \Iterator {
    yield 'variable' => [['first' => 'SELECT wrong'], [], [], 'The query of the variable "first" is not valid: server message'];
    yield 'command' => [[], ['SET wrong = 1'], [], 'The command "SET wrong = 1" in "dump.init_commands" is not valid: server message'];
    yield 'filter' => [[], [], ['where' => 'wrong = 1'], '"where" of the table "customer" is not valid: server message'];
    yield 'sort order' => [[], [], ['order_by' => 'wrong'], '"order_by" of the table "customer" is not valid: server message'];
  }

  public function testLostConnection(): void {
    // A lost connection isn't an error in the rules.
    $this->expectException(\PDOException::class);

    $this->checkQueries($this->createFailingPdo(2006), ['first' => 'SELECT 1'], [], []);
  }

  /**
   * Create a connection that fails to prepare any statement.
   */
  protected function createFailingPdo(int $code): \PDO {
    $exception = new \PDOException('server message');
    $exception->errorInfo = ['HY000', $code, 'server message'];
    $pdo = $this->createStub(\PDO::class);
    $pdo->method('prepare')->willThrowException($exception);

    return $pdo;
  }

  /**
   * Check the SQL of a configuration with 1 table.
   */
  protected function checkQueries(\PDO $pdo, array $variables, array $commands, array $rule): void {
    $connection = $this->createStub(Connection::class);
    $connection->method('getNativeConnection')->willReturn($pdo);
    $connection->method('quoteIdentifier')->willReturnCallback(static fn(string $name): string => '`' . $name . '`');
    $config = new Config(['variables' => $variables, 'dump' => ['init_commands' => $commands], 'tables' => ['customer' => $rule]]);

    self::callProtectedMethod(new RuleChecker(), 'checkQueries', [$config, $config, $connection]);
  }

  /**
   * Assert that a check passes, or fails with an error.
   */
  protected function assertCheck(string $method, array $arguments, ?string $expected_error): void {
    if ($expected_error === NULL) {
      $this->expectNotToPerformAssertions();
    }
    else {
      $this->expectException(ConfigException::class);
      $this->expectExceptionMessage($expected_error);
    }

    self::callProtectedMethod(new RuleChecker(), $method, $arguments);
  }

}
