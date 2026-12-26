<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration;

use AlexSkrypnyk\File\File;
use DrevOps\Sanitizer\Command\DatabaseCommand;
use DrevOps\Sanitizer\Command\ExportDbCommand;
use DrevOps\Sanitizer\Database\DatabaseExporter;
use DrevOps\Sanitizer\Database\RuleChecker;
use DrevOps\Sanitizer\Report\Report;
use DrevOps\Sanitizer\Tests\Traits\DrushTrait;
use Pdo\Mysql;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;

/**
 * Integration test for the "export db" command with a real database.
 */
#[CoversClass(ExportDbCommand::class)]
#[CoversClass(DatabaseCommand::class)]
#[CoversClass(DatabaseExporter::class)]
#[CoversClass(RuleChecker::class)]
#[CoversClass(Report::class)]
#[Group('database')]
final class ExportDbCommandDatabaseTest extends DatabaseTestCase {

  use DrushTrait;

  /**
   * The process group of an export that was started in the background.
   */
  protected string $exportGroup = '';

  protected function setUp(): void {
    parent::setUp();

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

  public function testFile(): void {
    $file = self::$sut . '/dump-{Y}.sql';
    $this->runExport("tables:\n  customer: {converters: {email: {converter: setValue, parameters: {value: new@example.com}}}}\n  log: {truncate: true}\n  missing: {converters: {any: {converter: setNull}}}", [$file]);

    $this->assertProcessSuccessful();
    $this->assertSame('', $this->processGet()->getOutput());
    $this->assertReport(['log'], ['customer: email']);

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

  /**
   * Test the report of a complete dump.
   *
   * @param string $rules
   *   The gdpr-dump configuration.
   * @param list<string> $expected_without_data
   *   The lines for the tables without data.
   * @param list<string> $expected_with_rules
   *   The lines for the tables with rules.
   */
  #[DataProvider('dataProviderReport')]
  public function testReport(string $rules, array $expected_without_data, array $expected_with_rules): void {
    $this->databaseExecute($this->databaseSource, 'CREATE TABLE log_old LIKE log; CREATE TABLE `<info>odd</info>` (id INT PRIMARY KEY, `<b>` VARCHAR(255))');

    $this->runExport($rules);

    $this->assertProcessSuccessful();
    $this->assertReport($expected_without_data, $expected_with_rules);
  }

  public static function dataProviderReport(): \Iterator {
    $converters = 'converters: {name: {converter: randomizeText}, email: {converter: randomizeEmail}}';

    yield 'no rules' => ['{}', [], []];
    yield 'pattern' => ['tables: {"log*": {truncate: true}, customer: {' . $converters . '}}', ['log', 'log_old'], ['customer: email, name']];
    yield 'missing table' => ['tables: {missing: {truncate: true}, other: {' . $converters . '}}', [], []];
    yield 'disabled rules' => ['tables: {log: {truncate: false}, log_old: {converters: {message: {converter: setNull, disabled: true}}}, customer: {converters: {name: {converter: setNull, disabled: true}, email: {converter: setNull}}}}', [], ['customer: email']];
    yield 'table without data that has rules' => ['tables: {customer: {truncate: true, ' . $converters . '}}', ['customer'], []];
    yield 'table with a part of its rows' => ['tables: {log: {limit: 1}}', [], []];
    yield 'excluded tables' => ['{tables_blacklist: [customer, "log_*"], tables: {"log*": {truncate: true}, customer: {' . $converters . '}}}', ['log'], []];
    yield 'included tables' => ['{tables_whitelist: [customer], tables: {"log*": {truncate: true}, customer: {' . $converters . '}}}', [], ['customer: email, name']];
    yield 'names with formatting' => ['tables: {"<info>odd</info>": {converters: {"<b>": {converter: setNull}}}}', [], ['<info>odd</info>: <b>']];
  }

  #[DataProvider('dataProviderMessagesWithoutValues')]
  public function testMessagesWithoutValues(array $arguments, bool $is_reported): void {
    $rules = '{email: {converter: setValue, parameters: {value: configured-value}}, name: {converter: %s}, note: {converter: randomizeText}, details: {converter: jsonData, parameters: {converters: {phone: {converter: setNull}}}}}';
    $rules = '{dump: {hex_blob: false}, tables: {log: {truncate: true}, customer: {converters: ' . $rules . '}}}';

    $this->runExport(sprintf($rules, 'randomizeText'), [self::$sut . '/dump.sql', ...$arguments]);
    $this->assertProcessSuccessful();
    $this->assertSame('', $this->processGet()->getOutput());
    $is_reported ? $this->assertReport(['log'], ['customer: details, email, name, note']) : $this->assertSame('', $this->processGet()->getErrorOutput());
    $this->assertNoValues($this->processGet()->getErrorOutput());

    // This converter fails on the first row, after the dump has started.
    $this->runExport(sprintf($rules, 'anonymizeDate'), [self::$sut . '/dump.sql', ...$arguments]);
    $this->assertSame(1, $this->processGet()->getExitCode());
    $this->assertSame('', $this->processGet()->getOutput());
    $this->assertProcessErrorOutputContains('[customer.name] Failed to convert the value');
    $this->assertProcessErrorOutputNotContains('Tables with');
    $this->assertNoValues($this->processGet()->getErrorOutput());
  }

  public static function dataProviderMessagesWithoutValues(): \Iterator {
    yield 'quiet' => [['--quiet'], FALSE];
    yield 'normal' => [[], TRUE];
    yield 'verbose' => [['-v'], TRUE];
    yield 'very verbose' => [['-vv'], TRUE];
    yield 'debug' => [['-vvv'], TRUE];
  }

  /**
   * Assert that a message has no value from the database or the configuration.
   */
  protected function assertNoValues(string $message): void {
    foreach (['real-secret', 'Real Secret', 'Other Secret', 'Party', 'configured-value', $this->databasePassword] as $value) {
      $this->assertStringNotContainsStringIgnoringCase($value, $message);
    }
  }

  public function testStandardOutput(): void {
    $this->runExport('tables: {customer: {converters: {email: {converter: setValue, parameters: {value: new@example.com}}}}}');

    $this->assertProcessSuccessful();
    $this->assertReport([], ['customer: email']);

    $dump = $this->processGet()->getOutput();
    $this->assertDump($dump);
    $this->databaseExecute($this->databaseTarget, $dump);
    $this->assertSame([['email' => 'new@example.com'], ['email' => NULL]], $this->databaseFetch($this->databaseTarget, 'SELECT email FROM customer ORDER BY id'));
  }

  public function testPipe(): void {
    $this->writeConfig('{}');
    $this->processRun('bash', ['-c', 'set -o pipefail; ./bin/sanitizer export db --config="$1" | gzip | gunzip', 'bash', self::$sut . '/sanitizer.yml'], [], $this->getVariables());

    $this->assertProcessSuccessful();
    $this->assertReport([], []);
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

  public function testDrushConnection(): void {
    $this->assertDrushConnection([], '{}');
  }

  #[DataProvider('dataProviderDrushTlsConnection')]
  #[Group('database-tls')]
  public function testDrushTlsConnection(array $pdo_options, string $rules): void {
    // MariaDB creates its own certificate only from version 11.4.
    if (($this->databaseFetch($this->databaseSource, "SHOW VARIABLES LIKE 'have_ssl'")[0]['Value'] ?? 'YES') !== 'YES') {
      $this->markTestSkipped('The server has no TLS.');
    }

    // The server refuses this user without TLS.
    $this->databaseAdmin->exec(sprintf("ALTER USER '%s'@'%%' REQUIRE SSL", $this->databaseUser));

    $this->assertDrushConnection($pdo_options, $rules);
  }

  public static function dataProviderDrushTlsConnection(): \Iterator {
    $verify = Mysql::ATTR_SSL_VERIFY_SERVER_CERT;

    yield 'TLS' => [[Mysql::ATTR_SSL_CIPHER => 'DEFAULT', $verify => FALSE], '{}'];
    yield 'configuration wins over an option of the site' => [[Mysql::ATTR_SSL_CIPHER => 'DEFAULT', $verify => TRUE], sprintf('database: {driver_options: {%d: false}}', $verify)];
  }

  /**
   * Assert that an export works with a connection from Drush.
   */
  protected function assertDrushConnection(array $pdo_options, string $rules): void {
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
    $this->assertReport([], []);
    $this->assertDump($this->processGet()->getOutput());
    $this->assertStringNotContainsString($this->databasePassword, $this->processGet()->getOutput());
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

  #[DataProvider('dataProviderTableOptions')]
  public function testTableOptions(string $rules, array $arguments, array $variables, array $expected): void {
    $this->databaseExecute($this->databaseSource, <<<'SQL'
      DROP VIEW customer_name, customer_id;
      CREATE TABLE log_archive (id INT PRIMARY KEY, message VARCHAR(255));
      INSERT INTO log_archive VALUES (1, 'real-secret-archive');
      CREATE TABLE cache (id INT PRIMARY KEY);
      INSERT INTO cache VALUES (1);
      SQL);

    ksort($expected);
    $this->runExport($rules, $arguments, $variables);

    $this->assertProcessSuccessful();
    $this->assertReport(array_keys($expected, 0, TRUE), []);
    $this->databaseExecute($this->databaseTarget, $this->processGet()->getOutput());

    $counts = [];

    foreach ($this->databaseFetch($this->databaseTarget, 'SHOW TABLES') as $row) {
      $table = (string) current($row);
      $counts[$table] = count($this->databaseFetch($this->databaseTarget, sprintf('SELECT * FROM `%s`', $table)));
    }

    ksort($counts);
    $this->assertSame($expected, $counts);
  }

  public static function dataProviderTableOptions(): \Iterator {
    $all = ['cache' => 1, 'customer' => 2, 'log' => 1, 'log_archive' => 1];
    $no_log = ['cache' => 1, 'customer' => 2, 'log_archive' => 1];

    yield 'neither' => ['{}', [], [], $all];

    yield 'structure, exact name' => ['{}', ['--structure-tables=log'], [], ['log' => 0] + $all];
    yield 'structure, wildcard' => ['{}', ['--structure-tables=log*'], [], ['log' => 0, 'log_archive' => 0] + $all];
    yield 'structure, list with spaces' => ['{}', ['--structure-tables=cache, log_*'], [], ['cache' => 0, 'log_archive' => 0] + $all];
    yield 'structure, variable' => ['{}', [], ['SANITIZER_DB_STRUCTURE_TABLES' => 'log'], ['log' => 0] + $all];
    yield 'structure, option wins over the variable' => ['{}', ['--structure-tables=cache'], ['SANITIZER_DB_STRUCTURE_TABLES' => 'log'], ['cache' => 0] + $all];
    yield 'structure, missing table' => ['{}', ['--structure-tables=missing'], [], $all];
    yield 'structure, added to the profile' => ['tables: {cache: {truncate: true}}', ['--structure-tables=log'], [], ['cache' => 0, 'log' => 0] + $all];
    yield 'structure, table with rules' => ['tables: {customer: {where: "id = 1", converters: {email: {converter: randomizeEmail}}}}', ['--structure-tables=customer'], [], ['customer' => 0] + $all];
    yield 'structure, wildcard over a table with rules' => ['tables: {customer: {converters: {email: {converter: randomizeEmail}}}}', ['--structure-tables=cust*'], [], ['customer' => 0] + $all];
    yield 'structure, wins over an earlier pattern' => ['tables: {"lo*": {truncate: false}, log: {limit: 1}}', ['--structure-tables=log'], [], ['log' => 0] + $all];
    yield 'structure, wins over a version rule' => ["version: '2.0'\nif_version: {'>=1.0': {tables: {log: {truncate: false}}}}", ['--structure-tables=log'], [], ['log' => 0] + $all];
    yield 'structure, pattern of the profile after another one' => ['tables: {customer: {converters: {email: {converter: setNull}, name: {converter: setNull}}}, "cust*": {converters: {email: {converter: setNull}}}}', ['--structure-tables=cust*'], [], ['customer' => 0] + $all];

    yield 'excluded, exact name' => ['{}', ['--exclude-tables=log'], [], $no_log];
    yield 'excluded, wildcard' => ['{}', ['--exclude-tables=log*'], [], ['cache' => 1, 'customer' => 2]];
    yield 'excluded, variable' => ['{}', [], ['SANITIZER_DB_EXCLUDE_TABLES' => 'log'], $no_log];
    yield 'excluded, missing table' => ['{}', ['--exclude-tables=missing'], [], $all];
    yield 'excluded, added to the profile' => ['tables_blacklist: [cache]', ['--exclude-tables=log'], [], ['customer' => 2, 'log_archive' => 1]];
    yield 'excluded, wins over the included tables of the profile' => ['tables_whitelist: [cache, log]', ['--exclude-tables=log'], [], ['cache' => 1]];

    yield 'excluded wins over structure' => ['{}', ['--structure-tables=log*', '--exclude-tables=log'], [], ['log_archive' => 0] + $no_log];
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
    $file = $this->createExistingDump();
    $this->runExport($rules, [$file]);

    $this->assertSame(2, $this->processGet()->getExitCode());
    $this->assertSame('', $this->processGet()->getOutput());
    $this->assertSame($expected_error, trim($this->processGet()->getErrorOutput()));
    $this->assertExistingDump($file);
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
    yield 'missing directory' => ['{}', ['missing-directory/dump.sql'], [], 'Cannot write "missing-directory/dump.sql": No such file or directory.'];
    yield 'value that a converter cannot read' => ['tables: {customer: {converters: {name: {converter: anonymizeDate}}}}', [], [], '[customer.name] Failed to convert the value "***" to a date.'];
  }

  #[DataProvider('dataProviderFullDisk')]
  public function testFullDisk(string $compression): void {
    if (!file_exists('/dev/full')) {
      $this->markTestSkipped('The system has no /dev/full device.');
    }

    $this->runExport('dump: {compress: ' . $compression . '}', ['/dev/full']);

    $this->assertSame(1, $this->processGet()->getExitCode());
    $this->assertProcessErrorOutputContains('No space left on device');
  }

  #[DataProvider('dataProviderFullDiskWithFile')]
  public function testFullDiskWithFile(string $compression): void {
    $this->databaseExecute($this->databaseSource, "INSERT INTO log VALUES (2, '" . bin2hex(random_bytes(100)) . "')");
    $this->databaseExecute($this->databaseSource, 'INSERT INTO log SELECT id + 2, SHA2(RAND(), 512) FROM log');
    $this->databaseExecute($this->databaseSource, 'CREATE TABLE noise AS SELECT a.id, SHA2(RAND(), 512) AS value FROM log a, log b, log c, log d');
    $file = $this->createExistingDump();
    $this->writeConfig('dump: {compress: ' . $compression . '}');

    // A limit on the size of a file fails a write the same way as a full disk.
    $this->processRun('bash', ['-c', 'trap "" XFSZ; ulimit -f 4; exec "$@"', 'bash', './bin/sanitizer', 'export', 'db', '--config=' . self::$sut . '/sanitizer.yml', $file], [], $this->getVariables());

    $this->assertSame(1, $this->processGet()->getExitCode());
    $this->assertProcessErrorOutputContains('File too large');
    $this->assertExistingDump($file);
  }

  public static function dataProviderFullDisk(): \Iterator {
    yield 'no compression' => ['none'];
    yield 'gzip' => ['gzip'];
    yield 'bzip2' => ['bzip2'];
  }

  public static function dataProviderFullDiskWithFile(): \Iterator {
    yield from self::dataProviderFullDisk();
  }

  #[DataProvider('dataProviderCompressedDump')]
  public function testCompressedDump(string $compression, string $reader): void {
    $this->runExport('dump: {compress: ' . $compression . '}', [self::$sut . '/dump']);
    $this->assertProcessSuccessful();
    $this->assertDump((string) file_get_contents($reader . self::$sut . '/dump'));
  }

  public static function dataProviderCompressedDump(): \Iterator {
    yield 'gzip' => ['gzip', 'compress.zlib://'];
    yield 'bzip2' => ['bzip2', 'compress.bzip2://'];
  }

  #[DataProvider('dataProviderLostConnection')]
  public function testLostConnection(bool $has_file): void {
    $file = $this->createExistingDump();
    $process = $this->startBlockedExport($has_file ? [$file] : []);

    try {
      $this->killExportConnection();
      $process->wait();
    }
    finally {
      $process->stop(0);
      $this->databaseAdmin->exec('UNLOCK TABLES');
    }

    $this->assertSame(1, $process->getExitCode());
    $this->assertNotSame('', $process->getErrorOutput());
    $this->assertStringNotContainsString($this->databasePassword, $process->getErrorOutput());
    $this->assertStringNotContainsString('-- Dump completed', $process->getOutput());
    $this->assertExistingDump($file);
  }

  public static function dataProviderLostConnection(): \Iterator {
    yield 'file' => [TRUE];
    yield 'standard output' => [FALSE];
  }

  public function testLostConnectionBetweenRows(): void {
    $this->databaseExecute($this->databaseSource, "CREATE TABLE large (id INT PRIMARY KEY AUTO_INCREMENT, value LONGTEXT); INSERT INTO large (value) VALUES (REPEAT('a', 1000000))");

    for ($i = 0; $i < 5; $i++) {
      $this->databaseExecute($this->databaseSource, 'INSERT INTO large (value) SELECT value FROM large');
    }

    $this->writeConfig('{}');
    $process = new Process(['./bin/sanitizer', 'export', 'db', '--config=' . self::$sut . '/sanitizer.yml'], self::$root, $this->getVariables());

    try {
      // Nobody reads the output yet, so the server waits in the middle of the
      // rows of the large table.
      $process->start();
      $this->waitFor(fn(): bool => $this->findExportConnections("INFO LIKE '%FROM `large`%'") !== []);
      $this->killExportConnection();
      $process->wait();
    }
    finally {
      $process->stop(0);
    }

    $this->assertSame(1, $process->getExitCode());
    $this->assertStringNotContainsString('-- Dump completed', $process->getOutput());
  }

  #[DataProvider('dataProviderInterruption')]
  public function testInterruption(int $signal, bool $has_file): void {
    $file = $this->createExistingDump();
    $process = $this->startBlockedExport($has_file ? [$file] : []);

    try {
      if ($has_file) {
        $files = array_values(array_diff(scandir(dirname($file)) ?: [], ['.', '..', 'dump.sql']));
        $this->assertCount(1, $files);
        $this->assertSame(0600, fileperms(dirname($file) . '/' . $files[0]) & 0777);
      }

      // A terminal sends the signal to the whole process group.
      $this->assertTrue(posix_kill(-(int) $this->exportGroup, $signal));
      $process->wait();
    }
    finally {
      $process->stop(0);
      $this->databaseAdmin->exec('UNLOCK TABLES');
    }

    $this->assertSame(128 + $signal, $process->getExitCode());
    $this->assertStringNotContainsString('-- Dump completed', $process->getOutput());
    // The cleanup runs after the app has ended.
    $this->waitFor(static fn(): bool => count(scandir(dirname($file)) ?: []) === 3);
    $this->assertExistingDump($file);
  }

  public static function dataProviderInterruption(): \Iterator {
    // The numbers are the same on Linux and macOS.
    foreach (['SIGHUP' => 1, 'SIGINT' => 2, 'SIGTERM' => 15] as $name => $signal) {
      yield $name . ', file' => [$signal, TRUE];
      yield $name . ', standard output' => [$signal, FALSE];
    }
  }

  public function testKilledApp(): void {
    $file = $this->createExistingDump();
    $process = $this->startBlockedExport([$file]);

    try {
      // The app leads the group, so this leaves the cleanup process running.
      $this->assertTrue(posix_kill((int) $this->exportGroup, 9));
      $process->wait();
    }
    finally {
      $process->stop(0);
      $this->databaseAdmin->exec('UNLOCK TABLES');
    }

    $this->assertSame(137, $process->getExitCode());
    $this->waitFor(static fn(): bool => count(scandir(dirname($file)) ?: []) === 3);
    $this->assertExistingDump($file);
  }

  /**
   * Start an export that waits for a locked table, after it wrote another one.
   */
  protected function startBlockedExport(array $arguments): Process {
    $this->writeConfig('{}');
    $this->databaseAdmin->exec(sprintf('LOCK TABLES `%s`.log WRITE', $this->databaseSource));

    // With job control, bash starts the app in its own process group.
    $script = 'set -m; "$@" & echo "$!" >&2; wait "$!"';
    $process = new Process(['bash', '-c', $script, 'bash', './bin/sanitizer', 'export', 'db', '--config=' . self::$sut . '/sanitizer.yml', ...$arguments], self::$root, $this->getVariables());
    $process->start();
    $this->waitFor(fn(): bool => $this->findExportConnections("STATE LIKE 'Waiting for table%'") !== []);
    $this->exportGroup = trim($process->getErrorOutput());
    $this->assertMatchesRegularExpression('/^\d+$/', $this->exportGroup);

    return $process;
  }

  /**
   * Get the server's IDs of the connections of the export.
   */
  protected function findExportConnections(string $condition): array {
    $statement = $this->databaseAdmin->query(sprintf("SELECT ID AS id FROM INFORMATION_SCHEMA.PROCESSLIST WHERE USER = '%s' AND %s", $this->databaseUser, $condition));
    $this->assertInstanceOf(\PDOStatement::class, $statement);

    return array_column($statement->fetchAll(), 'id');
  }

  /**
   * Close the connection of the export on the server.
   */
  protected function killExportConnection(): void {
    foreach ($this->findExportConnections('1 = 1') as $id) {
      $this->databaseAdmin->exec('KILL ' . $id);
    }
  }

  /**
   * Wait until a condition is met.
   */
  protected function waitFor(\Closure $condition): void {
    $end = microtime(TRUE) + 20;

    while (!$condition()) {
      $this->assertLessThan($end, microtime(TRUE), 'The condition was not met in 20 seconds.');
      usleep(20000);
    }
  }

  /**
   * Create a dump that a failed run must not change.
   */
  protected function createExistingDump(): string {
    $file = self::$sut . '/dumps/dump.sql';
    File::dump($file, 'existing');

    return $file;
  }

  /**
   * Assert that the existing dump is unchanged and alone in its directory.
   */
  protected function assertExistingDump(string $file): void {
    $this->assertSame(['.', '..', 'dump.sql'], scandir(dirname($file)));
    $this->assertSame('existing', File::read($file));
  }

}
