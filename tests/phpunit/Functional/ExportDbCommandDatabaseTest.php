<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Functional;

use AlexSkrypnyk\File\File;
use DrevOps\Sanitizer\Command\ExportDbCommand;
use DrevOps\Sanitizer\Database\DatabaseExporter;
use DrevOps\Sanitizer\Tests\Traits\DatabaseTrait;
use DrevOps\Sanitizer\Tests\Traits\DrushTrait;
use Pdo\Mysql;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Functional test for the "export db" command with a real database.
 */
#[CoversClass(ExportDbCommand::class)]
#[CoversClass(DatabaseExporter::class)]
#[Group('database')]
final class ExportDbCommandDatabaseTest extends FunctionalTestCase {

  use DatabaseTrait;
  use DrushTrait;

  protected function setUp(): void {
    parent::setUp();

    $this->databaseSetUp();
    $this->databaseExecute($this->databaseSource, <<<'SQL'
      CREATE TABLE customer (id INT PRIMARY KEY AUTO_INCREMENT, email VARCHAR(255), name VARCHAR(255), note TEXT, picture BLOB, details LONGBLOB) CHARACTER SET utf8mb4;
      INSERT INTO customer (email, name, note, picture, details) VALUES
        ('real-secret-1@example.com', 'Real Secret', 'Party 🎉; it''s "fine"', 0x00FF27005C0A80, '{"phone":"real-secret-phone"}'),
        (NULL, 'Other Secret', '', NULL, NULL);
      CREATE TABLE log (id INT PRIMARY KEY, message VARCHAR(255));
      INSERT INTO log VALUES (1, 'real-secret-log');
      CREATE VIEW customer_name AS SELECT id, name FROM customer;
      CREATE SQL SECURITY INVOKER VIEW customer_id AS SELECT id FROM customer;
      SQL);
  }

  protected function tearDown(): void {
    $this->databaseTearDown();

    parent::tearDown();
  }

  public function testFile(): void {
    $file = self::$sut . '/dump-{Y}.sql';
    $this->runExport("tables:\n  customer: {converters: {email: {converter: setValue, parameters: {value: new@example.com}}}}\n  log: {truncate: true}\n  missing: {converters: {any: {converter: setNull}}}", [$file]);

    $this->assertProcessSuccessful();
    $this->assertSame('', $this->processGet()->getOutput());
    $this->assertSame('', $this->processGet()->getErrorOutput());

    $dump = File::read($file);
    $this->assertDump($dump);
    $this->assertStringNotContainsString('real-secret-1', $dump);
    $this->assertStringNotContainsString('real-secret-log', $dump);
    $this->assertStringNotContainsString($this->databasePassword, $dump);
    $this->assertStringNotContainsString('DEFINER', $dump);
    $this->assertStringContainsString('SET NAMES utf8mb4', $dump);
    $this->assertStringContainsString('0x00FF27005C0A80', $dump);

    $this->databaseExecute($this->databaseTarget, $dump);
    $this->assertSame(['new@example.com', NULL], array_column($this->databaseFetch($this->databaseTarget, 'SELECT email FROM customer ORDER BY id'), 'email'));
    $this->assertSame([], $this->databaseFetch($this->databaseTarget, 'SELECT * FROM log'));

    foreach (['SELECT id, name, note, picture, details FROM customer ORDER BY id', 'SELECT * FROM customer_name ORDER BY id'] as $query) {
      $this->assertSame($this->databaseFetch($this->databaseSource, $query), $this->databaseFetch($this->databaseTarget, $query));
    }
  }

  public function testStandardOutput(): void {
    $this->runExport('tables: {customer: {converters: {email: {converter: setValue, parameters: {value: new@example.com}}}}}');

    $this->assertProcessSuccessful();
    $this->assertSame('', $this->processGet()->getErrorOutput());

    $dump = $this->processGet()->getOutput();
    $this->assertDump($dump);
    $this->databaseExecute($this->databaseTarget, $dump);
    $this->assertSame([['email' => 'new@example.com'], ['email' => NULL]], $this->databaseFetch($this->databaseTarget, 'SELECT email FROM customer ORDER BY id'));
  }

  public function testPipe(): void {
    $this->writeConfig('{}');
    $this->processRun('bash', ['-c', 'set -o pipefail; ./bin/sanitizer export db --config="$1" | gzip | gunzip', 'bash', self::$sut . '/sanitizer.yml'], [], $this->getVariables());

    $this->assertProcessSuccessful();
    $this->assertSame('', $this->processGet()->getErrorOutput());
    $this->assertDump($this->processGet()->getOutput());
  }

  #[DataProvider('dataProviderConnection')]
  public function testConnection(string $database_section, array $arguments, array $variables): void {
    $replace = fn(string $value): string => strtr($value, [
      '{host}' => $this->databaseHost,
      '{port}' => $this->databasePort,
      '{user}' => $this->databaseUser,
      '{password}' => $this->databasePassword,
      '{name}' => $this->databaseSource,
    ]);
    $unset_variables = array_fill_keys(array_keys($this->getVariables()), '');

    $this->writeConfig('database: ' . $replace($database_section));
    $this->processRun('./bin/sanitizer', ['export', 'db', '--config=' . self::$sut . '/sanitizer.yml', ...array_map($replace, $arguments)], [], array_map($replace, $variables) + $unset_variables);

    $this->assertProcessSuccessful();
    $this->assertDump($this->processGet()->getOutput());
  }

  public static function dataProviderConnection(): \Iterator {
    $options = ['--host={host}', '--port={port}', '--user={user}', '--database={name}'];
    $variables = ['SANITIZER_DB_HOST' => '{host}', 'SANITIZER_DB_PORT' => '{port}', 'SANITIZER_DB_USER' => '{user}', 'SANITIZER_DB_DATABASE' => '{name}', 'SANITIZER_DB_PASSWORD' => '{password}'];
    $wrong_variables = ['SANITIZER_DB_HOST' => 'wrong.invalid', 'SANITIZER_DB_PORT' => '1', 'SANITIZER_DB_USER' => 'wrong', 'SANITIZER_DB_DATABASE' => 'wrong', 'SANITIZER_DB_PASSWORD' => '{password}'];
    $wrong_section = '{host: wrong.invalid, port: 1, user: wrong, name: wrong, password: wrong}';

    yield 'configuration' => ['{host: "{host}", port: {port}, user: "{user}", password: "{password}", name: "{name}"}', [], []];
    yield 'URL in the configuration' => ['{url: "mysql://{user}:{password}@{host}:{port}/{name}"}', [], []];
    yield 'variables win over the configuration' => [$wrong_section, [], $variables];
    yield 'variables win over a URL' => ['{url: "mysql://wrong:wrong@wrong.invalid:1/wrong"}', [], $variables];
    yield 'variables win over a missing placeholder' => ['{password: "%env(SANITIZER_TEST_MISSING)%"}', [], $variables];
    yield 'options win over variables' => [$wrong_section, $options, $wrong_variables];
    yield 'password from the configuration' => ['{password: "{password}"}', $options, []];
  }

  #[DataProvider('dataProviderDrushConnection')]
  public function testDrushConnection(array $pdo_options, string $rules, bool $is_tls): void {
    // The server refuses this user without TLS.
    if ($is_tls) {
      $this->databaseAdmin->exec(sprintf("ALTER USER '%s'@'%%' REQUIRE SSL", $this->databaseUser));
    }

    $this->drushCreate(self::$sut, [
      'driver' => 'mysql',
      'database' => $this->databaseSource,
      'username' => $this->databaseUser,
      'password' => $this->databasePassword,
      'host' => $this->databaseHost,
      'port' => $this->databasePort,
      'pdo' => $pdo_options,
    ]);

    $this->runExport($rules, [], array_fill_keys(array_keys($this->getVariables()), ''));

    $this->assertProcessSuccessful();
    $this->assertSame('', $this->processGet()->getErrorOutput());
    $this->assertDump($this->processGet()->getOutput());
    $this->assertStringNotContainsString($this->databasePassword, $this->processGet()->getOutput());
  }

  public static function dataProviderDrushConnection(): \Iterator {
    $verify = Mysql::ATTR_SSL_VERIFY_SERVER_CERT;

    yield 'without TLS' => [[], '{}', FALSE];
    yield 'TLS' => [[Mysql::ATTR_SSL_CIPHER => 'DEFAULT', $verify => FALSE], '{}', TRUE];
    yield 'configuration wins over an option of the site' => [[Mysql::ATTR_SSL_CIPHER => 'DEFAULT', $verify => TRUE], sprintf('database: {driver_options: {%d: false}}', $verify), TRUE];
  }

  public function testDumpSettings(): void {
    $this->runExport('dump: {default_character_set: utf8, hex_blob: false, output: ignored.sql, skip_dump_date: true}');

    $this->assertProcessSuccessful();
    $dump = $this->processGet()->getOutput();
    $this->assertStringContainsString('SET NAMES utf8 ', $dump);
    $this->assertStringNotContainsString('0x00FF27', $dump);
    $this->assertStringEndsWith("-- Dump completed\n", $dump);
    $this->assertFileDoesNotExist('ignored.sql');
  }

  public function testOverlappingPatterns(): void {
    $this->runExport('tables: {"custom*": {converters: {note: {converter: setNull}}}, customer: {converters: {email: {converter: randomizeEmail}}}}');

    $this->assertSame(2, $this->processGet()->getExitCode());
    $this->assertSame('', $this->processGet()->getOutput());
    $this->assertSame('The rule for the column "customer.email" under "customer" is not used, because an earlier table pattern matches the same table. Put all converters of the table under 1 name.', trim($this->processGet()->getErrorOutput()));
  }

  public function testOverlappingPatternsWithSameColumn(): void {
    $this->runExport('tables: {customer: {converters: {email: {converter: setNull}}}, "custom*": {converters: {email: {converter: randomizeEmail}}}}');

    $this->assertProcessSuccessful();
  }

  public function testSqlMode(): void {
    $note = "\\'); DROP TABLE log; -- ";
    $this->databaseExecute($this->databaseSource, 'UPDATE customer SET note = 0x' . bin2hex($note) . ' WHERE id = 1');

    // The mode changes the quoting, and the dump is loaded without it.
    $this->runExport("dump: {init_commands: [\"SET SESSION sql_mode='NO_BACKSLASH_ESCAPES,ANSI_QUOTES'\"]}");

    $this->assertProcessSuccessful();
    $this->databaseExecute($this->databaseTarget, $this->processGet()->getOutput());
    $this->assertSame([['note' => $note]], $this->databaseFetch($this->databaseTarget, 'SELECT note FROM customer WHERE id = 1'));
    $this->assertCount(1, $this->databaseFetch($this->databaseTarget, 'SELECT * FROM log'));
  }

  public function testBinaryColumnWithoutHexadecimalForm(): void {
    $this->runExport("dump: {hex_blob: false}\ntables: {customer: {converters: {details: {converter: jsonData, parameters: {converters: {phone: {converter: setValue, parameters: {value: new-phone}}}}}}}}");

    $this->assertProcessSuccessful();
    $dump = $this->processGet()->getOutput();
    $this->assertStringNotContainsString('real-secret-phone', $dump);
    $this->databaseExecute($this->databaseTarget, $dump);
    $this->assertSame([['details' => '{"phone":"new-phone"}']], $this->databaseFetch($this->databaseTarget, 'SELECT details FROM customer WHERE id = 1'));
  }

  public function testBinaryColumnAllowedRules(): void {
    $this->runExport("tables: {customer: {converters: {picture: {converter: setNull}, details: {converter: jsonData, disabled: true}}}}");

    $this->assertProcessSuccessful();
    $this->databaseExecute($this->databaseTarget, $this->processGet()->getOutput());
    $this->assertSame([['picture' => NULL]], $this->databaseFetch($this->databaseTarget, 'SELECT picture FROM customer WHERE id = 1'));
  }

  #[DataProvider('dataProviderRefusedConfiguration')]
  public function testRefusedConfiguration(string $rules, string $expected_error): void {
    $this->runExport($rules, [self::$sut . '/dump.sql']);

    $this->assertSame(2, $this->processGet()->getExitCode());
    $this->assertSame('', $this->processGet()->getOutput());
    $this->assertSame($expected_error, trim($this->processGet()->getErrorOutput()));
    $this->assertFileDoesNotExist(self::$sut . '/dump.sql');
  }

  public static function dataProviderRefusedConfiguration(): \Iterator {
    yield 'missing column' => ['tables: {customer: {converters: {mail: {converter: setNull}}}}', 'The table "customer" uses a converter on an undefined column "mail".'];
    yield 'unknown converter' => ['tables: {customer: {converters: {email: {converter: other}}}}', 'The converter "other" is not defined.'];
    yield 'wrong converter parameters' => ['tables: {customer: {converters: {email: {converter: setValue}}}}', 'The parameter "value" is required.'];
    yield 'binary column' => ['tables: {"cust*": {converters: {details: {converter: jsonData, parameters: {converters: {phone: {converter: setNull}}}}}}}', 'The rule for the binary column "customer.details" cannot be used while "dump.hex_blob" is on. Use the "setNull" converter, or set "hex_blob: false" in the "dump" section.'];
  }

  #[DataProvider('dataProviderFailure')]
  public function testFailure(string $rules, array $arguments, array $variables, string $expected_error): void {
    $this->runExport($rules, $arguments, $variables);

    $this->assertSame(1, $this->processGet()->getExitCode());
    $error = $this->processGet()->getErrorOutput();
    $this->assertStringContainsString($expected_error, $error);
    $this->assertStringNotContainsString('real-secret', $error);
    $this->assertStringNotContainsString('Real Secret', $error);
    $this->assertStringNotContainsString($this->databasePassword, $error);
    $this->assertStringNotContainsString('-- Dump completed', $this->processGet()->getOutput());
  }

  public static function dataProviderFailure(): \Iterator {
    yield 'wrong password' => ['{}', [], ['SANITIZER_DB_PASSWORD' => 'wrong-password'], 'Access denied for user'];
    yield 'unknown database' => ['{}', ['--database=sanitizer_missing'], [], 'sanitizer_missing'];
    yield 'missing directory' => ['{}', ['missing-directory/dump.sql'], [], 'missing-directory/dump.sql'];
    yield 'value that a converter cannot read' => ['tables: {customer: {converters: {name: {converter: anonymizeDate}}}}', [], [], '[customer.name] Failed to convert the value "***" to a date.'];
  }

  public function testFullDisk(): void {
    if (!file_exists('/dev/full')) {
      $this->markTestSkipped('The system has no /dev/full device.');
    }

    $this->runExport('{}', ['/dev/full']);

    $this->assertSame(1, $this->processGet()->getExitCode());
    $this->assertProcessErrorOutputContains('No space left on device');
  }

  /**
   * Assert that a dump has nothing before its first or after its last line.
   */
  protected function assertDump(string $dump): void {
    $this->assertStringStartsWith('-- mysqldump-php ', $dump);
    $this->assertMatchesRegularExpression('/\n-- Dump completed on: [^\n]+\n$/D', $dump);
  }

  /**
   * Write a configuration file with 1 profile.
   */
  protected function writeConfig(string $rules): void {
    $rules = $rules === '{}' ? ' {}' : "\n        " . str_replace("\n", "\n        ", $rules);
    File::dump(self::$sut . '/sanitizer.yml', "sanitizer: {profile: site}\nprofiles:\n  site:\n    db:\n      gdpr_dump:" . $rules . "\n");
  }

  /**
   * Get the variables that connect as the user that can only read.
   */
  protected function getVariables(): array {
    return [
      'SANITIZER_DB_HOST' => $this->databaseHost,
      'SANITIZER_DB_PORT' => $this->databasePort,
      'SANITIZER_DB_USER' => $this->databaseUser,
      'SANITIZER_DB_PASSWORD' => $this->databasePassword,
      'SANITIZER_DB_DATABASE' => $this->databaseSource,
    ];
  }

  /**
   * Export the source database as the user that can only read.
   */
  protected function runExport(string $rules, array $arguments = [], array $variables = []): void {
    $this->writeConfig($rules);
    $this->processRun('./bin/sanitizer', ['--no-interaction', 'export', 'db', '--config=' . self::$sut . '/sanitizer.yml', ...$arguments], [], $variables + $this->getVariables());
  }

}
