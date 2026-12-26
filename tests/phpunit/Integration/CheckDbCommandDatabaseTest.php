<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration;

use DrevOps\Sanitizer\Command\CheckDbCommand;
use DrevOps\Sanitizer\Command\DatabaseCommand;
use DrevOps\Sanitizer\Database\DatabaseExporter;
use DrevOps\Sanitizer\Database\Rule\PlanBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Integration test for the "check db" command with a real database.
 */
#[CoversClass(CheckDbCommand::class)]
#[CoversClass(DatabaseCommand::class)]
#[CoversClass(DatabaseExporter::class)]
#[CoversClass(PlanBuilder::class)]
#[Group('database')]
final class CheckDbCommandDatabaseTest extends DatabaseTestCase {

  protected function setUp(): void {
    parent::setUp();

    $this->databaseExecute($this->databaseSource, <<<'SQL'
      CREATE TABLE customer (id INT PRIMARY KEY, email VARCHAR(255), name VARCHAR(255), details LONGBLOB) CHARACTER SET utf8mb4;
      INSERT INTO customer VALUES (1, 'real-secret@example.com', 'Real Secret', '{}');
      CREATE TABLE customer_address (id INT PRIMARY KEY, customer_id INT, city VARCHAR(255), type ENUM('home', 'work'), exact_type ENUM('home', 'work') CHARACTER SET utf8mb4 COLLATE utf8mb4_bin, FOREIGN KEY (customer_id) REFERENCES customer (id)) CHARACTER SET utf8mb4;
      INSERT INTO customer_address VALUES (1, 1, 'Real City', 'home', 'home');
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
    $valid = "The rules are valid.\nRules that match no table: 0\nTables with foreign keys to rows that are left out: ";

    yield 'no rules' => ['{}', $valid . "0\n"];
    yield 'rule' => ['tables: {customer: {columns: {email: randomizeEmail}}}', $valid . "0\n"];
    yield 'pattern' => ['tables: {"customer*": {columns: {id: {replace: setValue, value: 1}}}}', $valid . "0\n"];
    yield 'rows that other tables point to' => ['tables: {customer: {where: "name = \"Real Secret\" AND id IN (SELECT customer_id FROM customer_address)"}}', $valid . "1\n  customer_address: customer\n"];
    yield 'text with a colon and a comment in a condition' => ['tables: {customer: {where: "name <> \":name\" -- comment"}}', $valid . "1\n  customer_address: customer\n"];
    yield 'member of a list in another case' => ['tables: {customer_address: {columns: {type: {replace: setValue, value: HOME}, exact_type: {replace: setValue, value: work}}}}', $valid . "0\n"];
    yield 'missing tables' => [
      'tables: {missing: {columns: {any: setNull}, where: any = 1}, "cache_*": structure, "<info>": exclude, customer: keep}',
      "The rules are valid.\nRules that match no table: 3\n  <info>\n  cache_*\n  missing\nTables with foreign keys to rows that are left out: 0\n",
    ];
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
    yield 'missing columns' => ['tables: {customer: {columns: {mail: setNull, email: setNull}}, "customer*": {columns: {phone: setNull}}}', "The table \"customer\" has no column \"mail\".\nNo table that \"customer*\" matches has the column \"phone\".\n"];
    yield 'unknown key' => ['other: 1', 'Unknown key "other" in "profiles.site.db".'];
    yield 'rules of gdpr-dump' => ['gdpr_dump: {tables: {}}', '"gdpr_dump" is a key of gdpr-dump. Write the rules under "tables".'];
    yield 'unknown replacement' => ['tables: {customer: {columns: {email: other}}}', 'Unknown replacement "other"'];
    yield 'missing parameter' => ['tables: {customer: {columns: {email: setValue}}}', 'has no "value", which "setValue" needs.'];
    yield 'unknown formatter' => ['tables: {customer: {columns: {email: {replace: faker, formatter: other}}}}', 'The formatter "other" in "profiles.site.db.tables.customer.columns.email" is unknown.'];
    yield 'required column' => ['tables: {customer: {columns: {id: setNull}}}', 'The rule for "customer.id" is "setNull", but the column cannot be NULL.'];
    yield 'value that does not fit' => ['tables: {customer: {columns: {id: {replace: setValue, value: 3000000000}}}}', 'The rule for "customer.id" has a value that is out of the range of the column.'];
    yield 'member of a list with an exact collation in another case' => ['tables: {customer_address: {columns: {exact_type: {replace: setValue, value: HOME}}}}', 'The rule for "customer_address.exact_type" has a value that '];
    yield 'patterns that disagree' => ['tables: {"cust*": {columns: {email: setNull}}, "*": {columns: {email: randomizeEmail}}}', 'The patterns "cust*" and "*" have different rules for the column "email" of "customer".'];
    yield 'missing column in a filter' => ['tables: {customer: {where: mail = 1}}', '"where" of the table "customer" is not valid: it uses a column that does not exist (server error 1054).'];
    yield 'syntax of a filter' => ['tables: {"customer_*": {where: city = = 1}}', '"where" of the table "customer_address" is not valid: it has a syntax error (server error 1064).'];
    yield 'syntax of a filter with a value' => ['tables: {customer: {where: "name = = \"Real Secret\""}}', '"where" of the table "customer" is not valid: it has a syntax error (server error 1064).'];
    yield 'missing table in a filter' => ['tables: {customer: {where: "id IN (SELECT id FROM missing)"}}', 'it uses a table that does not exist (server error 1146).'];
    yield 'missing function in a filter' => ['tables: {customer: {where: "missing_function(id)"}}', 'the server refuses it (server error '];
    yield 'other statement in a filter' => ['tables: {customer: {where: "1 = 1); SELECT (1"}}', '"where" of the table "customer" is not valid: '];
  }

  public function testTableOptions(): void {
    $this->writeConfig('tables: {customer: {columns: {email: setNull}}}');

    foreach (['check', 'export'] as $command) {
      $this->runCommand($command, ['SANITIZER_DB_STRUCTURE_TABLES' => 'customer,cache_*', 'SANITIZER_DB_EXCLUDE_TABLES' => 'missing']);
      $this->assertProcessSuccessful();
      $this->assertProcessOutputNotContains('real-secret');

      if ($command === 'check') {
        $this->assertSame("The rules are valid.\nRules that match no table: 2\n  --exclude-tables: missing\n  --structure-tables: cache_*\nTables with foreign keys to rows that are left out: 1\n  customer_address: customer\n", $this->processGet()->getOutput());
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
    $this->assertProcessOutputContains(['The rules are valid.', '  comment_field_data', '  cache_*']);
    $this->assertProcessOutputNotContains('users_field_data');

    $this->writeConfig('tables: {users_field_data: {columns: {phone: setNull}}}');

    foreach (['check', 'export'] as $command) {
      $this->runCommand($command);
      $this->assertProcessErrorOutputContains('The table "users_field_data" has no column "phone".');
      $this->assertSame(2, $this->processGet()->getExitCode());
    }
  }

  public function testLockedTables(): void {
    $this->writeConfig('tables: {customer: {where: "id IN (SELECT customer_id FROM customer_address)", columns: {email: setNull}}}');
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
