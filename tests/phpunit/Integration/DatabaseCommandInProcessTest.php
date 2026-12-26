<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration;

use AlexSkrypnyk\File\File;
use AlexSkrypnyk\PhpunitHelpers\Traits\ApplicationTrait;
use AlexSkrypnyk\PhpunitHelpers\Traits\EnvTrait;
use DrevOps\Sanitizer\Command\CheckDbCommand;
use DrevOps\Sanitizer\Command\DatabaseCommand;
use DrevOps\Sanitizer\Command\ExportDbCommand;
use DrevOps\Sanitizer\Database\Dump\Connection;
use DrevOps\Sanitizer\Database\DatabaseExporter;
use DrevOps\Sanitizer\Database\DumpTarget;
use DrevOps\Sanitizer\Report\Report;
use DrevOps\Sanitizer\Tests\Traits\DrushTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Integration test for the database commands in the process of the test.
 *
 * PHPUnit measures the coverage of its own process only.
 */
#[CoversClass(CheckDbCommand::class)]
#[CoversClass(Connection::class)]
#[CoversClass(DatabaseCommand::class)]
#[CoversClass(DatabaseExporter::class)]
#[CoversClass(DumpTarget::class)]
#[CoversClass(ExportDbCommand::class)]
#[CoversClass(Report::class)]
#[Group('database')]
final class DatabaseCommandInProcessTest extends DatabaseTestCase {

  use ApplicationTrait;
  use DrushTrait;
  use EnvTrait;

  protected function setUp(): void {
    parent::setUp();

    self::envSetMultiple($this->getVariables());
    $this->databaseExecute($this->databaseSource, <<<'SQL'
      CREATE TABLE customer (id INT PRIMARY KEY, email VARCHAR(255), picture BLOB) CHARACTER SET utf8mb4;
      INSERT INTO customer VALUES (1, 'real-secret@example.com', x'00ff');
      CREATE TABLE log (id INT PRIMARY KEY, message VARCHAR(255)) CHARACTER SET utf8mb4;
      INSERT INTO log VALUES (1, 'real-secret message');
      SQL);
  }

  protected function tearDown(): void {
    self::envReset();
    $this->applicationTearDown();

    parent::tearDown();
  }

  public function testExport(): void {
    $this->writeConfig('tables: {customer: {columns: {email: {replace: setValue, value: new@example.com}}}}');
    $this->applicationInitFromCommand(ExportDbCommand::class);

    $this->applicationRun(['file' => self::$sut . '/dump', '--config' => self::$sut . '/sanitizer.yml', '--structure-tables' => 'log']);

    $this->assertApplicationSuccessful();
    $this->assertSame("Tables without data: 1\n  log\nTables with rules: 1\n  customer: email\n", $this->applicationGetTester()->getErrorOutput());
    $dump = File::read(self::$sut . '/dump');
    $this->assertDump($dump);
    $this->assertStringNotContainsString('real-secret', $dump);
    $this->databaseLoad($this->databaseTarget, $dump);
    $this->assertSame([['email' => 'new@example.com', 'picture' => '00FF']], $this->databaseFetch($this->databaseTarget, 'SELECT email, HEX(picture) AS picture FROM customer'));
    $this->assertSame([], $this->databaseFetch($this->databaseTarget, 'SELECT id FROM log'));
  }

  /**
   * Test the warning about a connection without TLS.
   *
   * The address 0.0.0.0 reaches this machine, but is not a loopback address. It
   * replaces the address of a test server that is on this machine.
   */
  #[DataProvider('dataProviderExposedConnection')]
  public function testExposedConnection(string $command, string $source): void {
    $host = Connection::isExposed(['host' => $this->databaseHost]) ? $this->databaseHost : '0.0.0.0';
    $options = [];

    if ($source === 'option') {
      $options = ['--host' => $host];
    }
    elseif ($source === 'variable') {
      self::envSet('SANITIZER_DB_HOST', $host);
    }
    else {
      self::envSetMultiple(array_fill_keys(array_keys($this->getVariables()), ''));
      $this->drushCreate(self::$sut, ['driver' => 'mysql', 'database' => $this->databaseSource, 'username' => $this->databaseUser, 'password' => $this->databasePassword, 'host' => $host, 'port' => $this->databasePort]);
    }

    $this->writeConfig('{}');
    $this->applicationInitFromCommand($command);
    $arguments = $options + ['--config' => self::$sut . '/sanitizer.yml'] + ($command === ExportDbCommand::class ? ['file' => self::$sut . '/dump'] : []);
    $this->applicationRun($arguments);

    $this->assertApplicationSuccessful();
    $error = $this->applicationGetTester()->getErrorOutput();
    $this->assertStringStartsWith('Warning: The connection to the database server does not use TLS, and the server is not on this machine.', $error);
    $this->assertSame(1, substr_count($error, 'Warning: '));

    foreach ([$host, $this->databasePort, $this->databaseUser, $this->databasePassword, $this->databaseSource] as $value) {
      $this->assertStringNotContainsString($value, $error);
    }

    $this->assertStringNotContainsString('Warning', $this->applicationGetTester()->getDisplay());

    $this->applicationRun($arguments + ['--quiet' => TRUE]);
    $this->assertSame('', $this->applicationGetTester()->getErrorOutput());
  }

  public static function dataProviderExposedConnection(): \Iterator {
    foreach (['export' => ExportDbCommand::class, 'check' => CheckDbCommand::class] as $name => $command) {
      foreach (['option', 'variable', 'Drush'] as $source) {
        yield $name . ', ' . $source => [$command, $source];
      }
    }
  }

  public function testExportOfStructuredData(): void {
    $this->databaseExecute($this->databaseSource, "UPDATE customer SET picture = '{\"phone\":\"real-secret\"}'; INSERT INTO customer VALUES (2, NULL, 'damaged real-secret')");
    $this->writeConfig('tables: {customer: {columns: {email: setNull, picture: {replace: jsonData, values: {phone: setNull, typo: setNull}}}}}');
    $this->applicationInitFromCommand(ExportDbCommand::class);

    $this->applicationRun(['file' => self::$sut . '/dump', '--config' => self::$sut . '/sanitizer.yml', '--exclude-tables' => 'log']);

    $this->assertApplicationSuccessful();
    $this->assertSame("Tables without data: 0\nTables with rules: 1\n  customer: email, picture\nColumns with values that could not be read and were emptied: 1\n  customer.picture: 1\nColumns with paths that no row had: 1\n  customer.picture: typo\n", $this->applicationGetTester()->getErrorOutput());
    $this->databaseLoad($this->databaseTarget, File::read(self::$sut . '/dump'));
    $this->assertSame([['picture' => '{"phone":null}'], ['picture' => '{}']], $this->databaseFetch($this->databaseTarget, 'SELECT picture FROM customer ORDER BY id'));
  }

  public function testPreset(): void {
    $this->preset = 'drupal';
    $this->writeConfig('{}');
    $this->applicationInitFromCommand(CheckDbCommand::class);

    $this->applicationRun(['--config' => self::$sut . '/sanitizer.yml'], [], TRUE);
    $this->assertSame(2, $this->applicationGetTester()->getStatusCode());
    $this->assertApplicationErrorOutputContains('The database has no "users_field_data" table');

    $this->databaseExecute($this->databaseSource, 'CREATE TABLE users_field_data (uid INT PRIMARY KEY, pass VARCHAR(255), mail VARCHAR(254), init VARCHAR(254))');
    $this->applicationRun(['--config' => self::$sut . '/sanitizer.yml']);
    $this->assertApplicationSuccessful();
  }

  public function testCheck(): void {
    $this->writeConfig('tables: {customer: {where: id = 1, columns: {email: [{replace: setNull, when: {id: 1}}, keep]}}, missing: structure}');
    $this->applicationInitFromCommand(CheckDbCommand::class);

    $this->applicationRun(['--config' => self::$sut . '/sanitizer.yml']);

    $this->assertApplicationSuccessful();
    $this->assertSame("The rules are valid.\nRules that match no table: 1\n  missing\nTables with foreign keys to rows that are left out: 0\n", $this->applicationGetTester()->getDisplay());
  }

  #[DataProvider('dataProviderRefusedRules')]
  public function testRefusedRules(string $rules, string $expected_error): void {
    $this->writeConfig($rules);
    $this->applicationInitFromCommand(CheckDbCommand::class);

    $this->applicationRun(['--config' => self::$sut . '/sanitizer.yml'], [], TRUE);

    $this->assertSame(2, $this->applicationGetTester()->getStatusCode());
    $this->assertApplicationErrorOutputContains($expected_error);
    $this->assertApplicationAnyOutputNotContains('real-secret');
  }

  public static function dataProviderRefusedRules(): \Iterator {
    yield 'missing column' => ['tables: {customer: {columns: {mail: setNull}}}', 'The table "customer" has no column "mail".'];
    yield 'required column' => ['tables: {customer: {columns: {id: setNull}}}', 'The rule for "customer.id" is "setNull", but the column cannot be NULL.'];
    yield 'missing column in a filter' => ['tables: {customer: {where: missing = 1}}', '"where" of the table "customer" is not valid: '];
  }

}
