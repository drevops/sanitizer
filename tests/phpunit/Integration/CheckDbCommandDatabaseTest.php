<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration;

use DrevOps\Sanitizer\Command\CheckDbCommand;
use DrevOps\Sanitizer\Command\DatabaseCommand;
use DrevOps\Sanitizer\Database\DatabaseExporter;
use DrevOps\Sanitizer\Database\RuleChecker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Integration test for the "check db" command with a real database.
 */
#[CoversClass(CheckDbCommand::class)]
#[CoversClass(DatabaseCommand::class)]
#[CoversClass(DatabaseExporter::class)]
#[CoversClass(RuleChecker::class)]
#[Group('database')]
final class CheckDbCommandDatabaseTest extends DatabaseTestCase {

  protected function setUp(): void {
    parent::setUp();

    $this->databaseExecute($this->databaseSource, <<<'SQL'
      CREATE TABLE customer (id INT PRIMARY KEY, email VARCHAR(255), name VARCHAR(255), details LONGBLOB) CHARACTER SET utf8mb4;
      INSERT INTO customer VALUES (1, 'real-secret@example.com', 'Real Secret', '{}');
      CREATE TABLE customer_address (id INT PRIMARY KEY, customer_id INT, city VARCHAR(255), FOREIGN KEY (customer_id) REFERENCES customer (id)) CHARACTER SET utf8mb4;
      INSERT INTO customer_address VALUES (1, 1, 'Real City');
      SQL);
  }

  #[DataProvider('dataProviderAcceptedRules')]
  public function testAcceptedRules(string $rules, string $expected_output): void {
    $this->writeConfig($rules);

    $this->runCommand('check');
    $this->assertSame('', $this->processGet()->getErrorOutput());
    $this->assertSame($expected_output, $this->processGet()->getOutput());
    $this->assertSame(0, $this->processGet()->getExitCode());

    $this->runCommand('export');
    $this->assertStringStartsWith('Tables without data: ', $this->processGet()->getErrorOutput());
    $this->assertProcessOutputContains('-- Dump completed');
    $this->assertSame(0, $this->processGet()->getExitCode());
  }

  public static function dataProviderAcceptedRules(): \Iterator {
    $valid = "The rules are valid.\nRules that match no table: 0\n";

    yield 'no rules' => ['{}', $valid];
    yield 'converter' => ['tables: {customer: {converters: {email: {converter: randomizeEmail}}}}', $valid];
    yield 'pattern' => ['tables: {"customer*": {converters: {id: {converter: setValue, parameters: {value: 1}}}, limit: 1}}', $valid];
    yield 'disabled converter of a missing column' => ['tables: {customer: {converters: {mail: {converter: setNull, disabled: true}}}}', $valid];
    yield 'missing tables' => [
      "tables: {missing: {converters: {any: {converter: setNull}}, where: any = 1}, \"cache_*\": {truncate: true}, \"<info>\": {truncate: true}, customer: {truncate: false}}\ntables_whitelist: [customer, other]\ntables_blacklist: [\"old_*\"]",
      "The rules are valid.\nRules that match no table: 5\n  tables: <info>\n  tables: cache_*\n  tables: missing\n  tables_blacklist: old_*\n  tables_whitelist: other\n",
    ];
    yield 'filters' => ["tables: {customer: {where: \"name = \\\"Real Secret\\\" AND id IN (SELECT customer_id FROM customer_address)\", order_by: \"name DESC, id\", limit: 5}}", $valid];
    yield 'variables' => ["variables: {email: \"SELECT email FROM customer WHERE id = 1\"}\ntables: {customer: {where: \"email = @email\", converters: {name: {converter: setValue, parameters: {value: new}, condition: \"{{email}} === @email\"}}}}", $valid];
    yield 'commands' => ['dump: {init_commands: ["SET NAMES utf8mb4", "SET SESSION sql_mode=\'ANSI_QUOTES\'", "SET @first = 1"]}', $valid];
    yield 'conditions' => ['tables: {customer: {skip_conversion_if: "{{id}} === 5", converters: {name: {converter: chain, parameters: {converters: [{converter: toLower, condition: "strlen({{name}}) > 2"}]}}}}}', $valid];
  }

  #[DataProvider('dataProviderRefusedRules')]
  public function testRefusedRules(string $rules, string $expected_error): void {
    $this->writeConfig($rules);

    foreach (['check', 'export'] as $command) {
      $this->runCommand($command);
      $this->assertStringContainsString($expected_error, $this->processGet()->getErrorOutput());
      $this->assertStringNotContainsString('Real', $this->processGet()->getErrorOutput());
      $this->assertSame('', $this->processGet()->getOutput());
      $this->assertSame(2, $this->processGet()->getExitCode());
    }
  }

  public static function dataProviderRefusedRules(): \Iterator {
    yield 'missing columns' => [
      'tables: {customer: {converters: {mail: {converter: setNull}, email: {converter: setNull}, 12: {converter: setNull}}}, "customer*": {converters: {mail: {converter: setNull}}}}',
      "The table \"customer\" uses a converter on an undefined column \"mail\".\nThe table \"customer\" uses a converter on an undefined column \"12\".\nThe table \"customer_address\" uses a converter on an undefined column \"mail\".\n",
    ];
    yield 'unknown key' => ['other: 1', 'The property other is not defined'];
    yield 'unknown converter' => ['tables: {customer: {converters: {email: {converter: other}}}}', 'The converter "other" is not defined.'];
    yield 'wrong converter parameters' => ['tables: {customer: {converters: {email: {converter: setValue}}}}', 'The parameter "value" is required.'];
    yield 'unknown formatter' => ['tables: {customer: {converters: {email: {converter: faker, parameters: {formatter: other}}}}}', 'Faker formatter error'];
    yield 'binary column' => ['tables: {customer: {converters: {details: {converter: randomizeText}}}}', 'The rule for the binary column "customer.details" cannot be used'];
    yield 'overlapping patterns' => ['tables: {"cust*": {converters: {id: {converter: setNull}}}, customer: {converters: {email: {converter: setNull}}}}', 'The rule for the column "customer.email" under "customer" is not used'];
    yield 'disabled rule in an earlier pattern' => ['tables: {customer: {converters: {email: {converter: setNull, disabled: true}}}, "*customer": {converters: {email: {converter: setNull}}}}', 'The rule for the column "customer.email" under "*customer" is not used'];
    yield 'missing column in a filter' => ['tables: {customer: {where: mail = 1}}', '"where" of the table "customer" is not valid: '];
    yield 'syntax of a filter' => ['tables: {"customer_*": {where: city = = 1}}', '"where" of the table "customer_address" is not valid: '];
    yield 'missing column in a sort order' => ['tables: {customer: {order_by: "id, mail"}}', '"order_by" of the table "customer" is not valid: '];
    yield 'missing table in a variable' => ['variables: {first: SELECT id FROM missing}', 'The query of the variable "first" is not valid: '];
    yield 'forbidden query in a variable' => ['variables: {first: DELETE FROM customer}', 'Forbidden keyword "delete" found in query'];
    yield 'wrong command' => ['dump: {init_commands: ["SET missing_variable = 1"]}', 'The command "SET missing_variable = 1" in "dump.init_commands" is not valid: '];
    yield 'syntax of a condition' => ['tables: {customer: {converters: {name: {converter: chain, parameters: {converters: [{converter: toLower, condition: "{{id}} === "}]}}}}}', 'The condition "{{id}} === " of the table "customer" is not valid: '];
    yield 'syntax of a skip condition' => ['tables: {customer: {skip_conversion_if: "({{id}}"}}', 'The condition "({{id}}" of the table "customer" is not valid: '];
  }

  public function testTableOptions(): void {
    $this->writeConfig('tables: {customer: {converters: {id: {converter: setNull}}}, "*customer": {converters: {email: {converter: setNull}}}}');

    foreach (['check', 'export'] as $command) {
      $this->runCommand($command);
      $this->assertProcessErrorOutputContains('The rule for the column "customer.email" under "*customer" is not used');
      $this->assertSame(2, $this->processGet()->getExitCode());

      // Without the data of the table, the unused rule leaves no real value.
      $this->runCommand($command, ['SANITIZER_DB_STRUCTURE_TABLES' => 'customer,cache_*', 'SANITIZER_DB_EXCLUDE_TABLES' => 'missing']);
      $this->assertProcessSuccessful();
      $this->assertProcessOutputNotContains('real-secret');

      if ($command === 'check') {
        $this->assertSame("The rules are valid.\nRules that match no table: 2\n  tables: cache_*\n  tables_blacklist: missing\n", $this->processGet()->getOutput());
      }
    }
  }

  public function testPreset(): void {
    $this->preset = 'drupal';
    $this->writeConfig('{}');

    foreach (['check', 'export'] as $command) {
      $this->runCommand($command);
      $this->assertProcessErrorOutputContains('The database has no "users_field_data" table, so the preset "drupal" does not match it.');
      $this->assertSame('', $this->processGet()->getOutput());
      $this->assertSame(2, $this->processGet()->getExitCode());
    }

    $this->databaseExecute($this->databaseSource, 'CREATE TABLE users_field_data (uid INT PRIMARY KEY, pass VARCHAR(255), mail VARCHAR(254), init VARCHAR(254))');
    $this->runCommand('check');

    $this->assertProcessSuccessful();
    $this->assertProcessOutputContains(['The rules are valid.', '  tables: comment_field_data', '  tables: cache_*']);
    $this->assertProcessOutputNotContains('users_field_data');

    $this->writeConfig('tables: {users_field_data: {converters: {phone: {converter: setNull}}}}');

    foreach (['check', 'export'] as $command) {
      $this->runCommand($command);
      $this->assertProcessErrorOutputContains('The table "users_field_data" uses a converter on an undefined column "phone".');
      $this->assertSame(2, $this->processGet()->getExitCode());
    }
  }

  public function testLockedTables(): void {
    $this->writeConfig("variables: {email: SELECT email FROM customer}\ntables: {customer: {where: \"id > 0\", order_by: id, limit: 1, converters: {email: {converter: setNull}}}}");
    $this->databaseAdmin->exec(sprintf('LOCK TABLES `%1$s`.customer WRITE, `%1$s`.customer_address WRITE', $this->databaseSource));

    try {
      // Reading a row of a locked table would wait until the process times out.
      $this->runCommand('check', [], 20);
    }
    finally {
      $this->databaseAdmin->exec('UNLOCK TABLES');
    }

    $this->assertProcessSuccessful();
  }

  #[DataProvider('dataProviderFailedConnection')]
  public function testFailedConnection(array $variables, string $expected_error): void {
    $this->writeConfig('{}');

    foreach (['check', 'export'] as $command) {
      $this->runCommand($command, $variables);
      $this->assertProcessErrorOutputContains($expected_error);
      $this->assertStringNotContainsString($this->databasePassword, $this->processGet()->getErrorOutput());
      $this->assertSame('', $this->processGet()->getOutput());
      $this->assertSame(1, $this->processGet()->getExitCode());
    }
  }

  public static function dataProviderFailedConnection(): \Iterator {
    yield 'wrong password' => [['SANITIZER_DB_PASSWORD' => 'wrong-password'], 'Access denied for user'];
    yield 'unknown database' => [['SANITIZER_DB_DATABASE' => 'sanitizer_missing'], 'sanitizer_missing'];
  }

  /**
   * Run "check db" or "export db" as the user that can only read.
   */
  protected function runCommand(string $command, array $variables = [], int $timeout = 60): void {
    $this->processRun('./bin/sanitizer', ['--no-interaction', $command, 'db', '--config=' . self::$sut . '/sanitizer.yml'], [], $variables + $this->getVariables(), $timeout);
  }

}
