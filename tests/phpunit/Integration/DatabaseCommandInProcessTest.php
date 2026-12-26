<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration;

use AlexSkrypnyk\File\File;
use AlexSkrypnyk\PhpunitHelpers\Traits\ApplicationTrait;
use AlexSkrypnyk\PhpunitHelpers\Traits\EnvTrait;
use DrevOps\Sanitizer\Command\CheckDbCommand;
use DrevOps\Sanitizer\Command\DatabaseCommand;
use DrevOps\Sanitizer\Command\ExportDbCommand;
use DrevOps\Sanitizer\Database\DatabaseExporter;
use DrevOps\Sanitizer\Database\DumpTarget;
use DrevOps\Sanitizer\Database\RuleChecker;
use DrevOps\Sanitizer\Database\TypeAdapter;
use DrevOps\Sanitizer\Report\Report;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Integration test for the database commands in the process of the test.
 *
 * PHPUnit measures the coverage of its own process only.
 */
#[CoversClass(CheckDbCommand::class)]
#[CoversClass(DatabaseCommand::class)]
#[CoversClass(DatabaseExporter::class)]
#[CoversClass(DumpTarget::class)]
#[CoversClass(ExportDbCommand::class)]
#[CoversClass(Report::class)]
#[CoversClass(RuleChecker::class)]
#[CoversClass(TypeAdapter::class)]
#[Group('database')]
final class DatabaseCommandInProcessTest extends DatabaseTestCase {

  use ApplicationTrait;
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

  #[DataProvider('dataProviderExport')]
  public function testExport(string $compression): void {
    $this->writeConfig("dump: {compress: " . $compression . "}\ntables: {customer: {converters: {email: {converter: setValue, parameters: {value: new@example.com}}}}}");
    $this->applicationInitFromCommand(ExportDbCommand::class);

    $this->applicationRun(['file' => self::$sut . '/dump', '--config' => self::$sut . '/sanitizer.yml', '--structure-tables' => 'log']);

    $this->assertApplicationSuccessful();
    $this->assertSame("Tables without data: 1\n  log\nTables with rules: 1\n  customer: email\n", $this->applicationGetTester()->getErrorOutput());
    $dump = File::read(self::$sut . '/dump');
    $dump = $compression === 'gzip' ? (string) gzdecode($dump) : $dump;
    $this->assertDump($dump);
    $this->assertStringNotContainsString('real-secret', $dump);
    $this->databaseLoad($this->databaseTarget, $dump);
    $this->assertSame([['email' => 'new@example.com', 'picture' => '00FF']], $this->databaseFetch($this->databaseTarget, 'SELECT email, HEX(picture) AS picture FROM customer'));
    $this->assertSame([], $this->databaseFetch($this->databaseTarget, 'SELECT id FROM log'));
  }

  public static function dataProviderExport(): \Iterator {
    yield 'no compression' => ['none'];
    yield 'gzip' => ['gzip'];
  }

  public function testCheck(): void {
    $this->writeConfig('tables: {customer: {where: id = 1, order_by: id, converters: {email: {converter: setNull, condition: "{{id}} === 1"}}}, missing: {truncate: true}}');
    $this->applicationInitFromCommand(CheckDbCommand::class);

    $this->applicationRun(['--config' => self::$sut . '/sanitizer.yml']);

    $this->assertApplicationSuccessful();
    $this->assertSame("The rules are valid.\nRules that match no table: 1\n  tables: missing\n", $this->applicationGetTester()->getDisplay());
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
    yield 'missing column' => ['tables: {customer: {converters: {mail: {converter: setNull}}}}', 'The table "customer" uses a converter on an undefined column "mail".'];
    yield 'binary column' => ['tables: {customer: {converters: {picture: {converter: randomizeText}}}}', 'The rule for the binary column "customer.picture" cannot be used'];
    yield 'syntax of a condition' => ['tables: {customer: {skip_conversion_if: "{{id}} =="}}', 'The condition "{{id}} ==" of the table "customer" is not valid: '];
    yield 'missing column in a filter' => ['tables: {customer: {where: missing = 1}}', '"where" of the table "customer" is not valid: '];
  }

}
