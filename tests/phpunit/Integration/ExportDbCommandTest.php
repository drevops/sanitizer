<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration;

use AlexSkrypnyk\File\File;
use AlexSkrypnyk\PhpunitHelpers\Traits\EnvTrait;
use DrevOps\Sanitizer\Application;
use DrevOps\Sanitizer\Command\DatabaseCommand;
use DrevOps\Sanitizer\Command\ExportDbCommand;
use DrevOps\Sanitizer\Database\DatabaseExporter;
use DrevOps\Sanitizer\Database\RuleChecker;
use DrevOps\Sanitizer\Tests\Traits\DrushTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * Integration test for the "export db" command without a database.
 */
#[CoversClass(ExportDbCommand::class)]
#[CoversClass(DatabaseCommand::class)]
#[CoversClass(DatabaseExporter::class)]
#[CoversClass(RuleChecker::class)]
#[Group('command')]
final class ExportDbCommandTest extends IntegrationTestCase {

  use DrushTrait;
  use EnvTrait;

  protected const array VARIABLES = [
    'SANITIZER_CONFIG',
    'SANITIZER_PROFILE',
    'SANITIZER_DB_HOST',
    'SANITIZER_DB_PORT',
    'SANITIZER_DB_USER',
    'SANITIZER_DB_PASSWORD',
    'SANITIZER_DB_DATABASE',
    'SANITIZER_DB_STRUCTURE_TABLES',
    'SANITIZER_DB_EXCLUDE_TABLES',
  ];

  protected function setUp(): void {
    parent::setUp();

    self::envUnsetMultiple(self::VARIABLES);
  }

  protected function tearDown(): void {
    self::envUnsetMultiple(self::VARIABLES);

    parent::tearDown();
  }

  #[DataProvider('dataProviderRefusedConfiguration')]
  public function testRefusedConfiguration(string $rules, array $arguments, string $expected_error): void {
    $tester = $this->runExport($rules, $arguments);

    $this->assertSame($expected_error, trim($tester->getErrorOutput()));
    $this->assertSame(2, $tester->getStatusCode());
    $this->assertSame('', $tester->getDisplay());
  }

  public static function dataProviderRefusedConfiguration(): \Iterator {
    $schema_error = "The following errors were detected:\n  - ";

    yield 'empty file' => ['{}', ['file' => ''], 'The path to the dump file is empty.'];
    yield 'URL as the file' => ['{}', ['file' => 'php://stdout'], 'The dump file "php://stdout" is a URL, not a path.'];
    yield 'empty host' => ['{}', ['--host' => ''], 'The "--host" option is empty.'];
    yield 'empty database' => ['{}', ['--database' => ''], 'The "--database" option is empty.'];
    yield 'empty structure tables' => ['{}', ['--structure-tables' => ''], 'The "--structure-tables" option is empty.'];
    yield 'empty excluded tables' => ['{}', ['--exclude-tables' => ''], 'The "--exclude-tables" option is empty.'];
    yield 'empty name in structure tables' => ['{}', ['--structure-tables' => 'log,,cache'], 'The "--structure-tables" option has an empty table name.'];
    yield 'empty name in excluded tables' => ['{}', ['--exclude-tables' => 'log, '], 'The "--exclude-tables" option has an empty table name.'];
    yield 'rule that is not a map with structure tables' => ['{tables: {log: text}}', ['--structure-tables' => 'log'], $schema_error . "[tables] Object value found, but an array is required\n  - [tables.log] String value found, but an object is required\n  - [tables] Failed to match exactly one schema"];
    yield 'text as the excluded tables of the profile' => ['{tables_blacklist: text}', ['--exclude-tables' => 'log'], $schema_error . '[tables_blacklist] String value found, but an array is required'];
    yield 'text as a port' => ['{}', ['--port' => 'abc'], 'The database port "abc" is not a number from 1 to 65535.'];
    yield 'port out of range' => ['{}', ['--port' => '65536'], 'The database port "65536" is not a number from 1 to 65535.'];
    yield 'unknown key' => ['{other: 1}', [], $schema_error . 'The property other is not defined and the definition does not allow additional properties'];
    yield 'text as the dump section' => ['{dump: text}', [], $schema_error . '[dump] String value found, but an object is required'];
    yield 'empty database section' => ['{database: null}', [], $schema_error . '[database] NULL value found, but an object is required'];
    yield 'missing placeholder variable' => ['{database: {name: "%env(SANITIZER_TEST_MISSING)%"}}', [], 'The environment variable "SANITIZER_TEST_MISSING" is not defined.'];
    yield 'invalid URL' => ['{database: {url: "mysql//user:secret@localhost/name"}}', [], 'The value "***" is not a valid database URL.'];
    yield 'number in extends' => ['{extends: [1]}', [], '"extends" in the gdpr-dump configuration must be a path or a list of paths.'];
    yield 'empty extends' => ['{extends: ""}', [], '"extends" in the gdpr-dump configuration must be a path or a list of paths.'];
  }

  #[DataProvider('dataProviderDrushPrecedence')]
  public function testDrushPrecedence(string $rules, array $arguments, array $variables, bool $is_drush_used, string $expected_error, int $expected_code = 1): void {
    $this->drushCreate(self::$sut, ['driver' => 'mysql', 'database' => 'site', 'username' => 'drush', 'password' => 'drush-secret', 'unix_socket' => self::$sut . '/drush.sock']);
    self::envSetMultiple($variables);

    $tester = $this->runExport($rules, $arguments);

    $this->assertStringContainsString($expected_error, $tester->getErrorOutput());
    $this->assertStringNotContainsString('drush-secret', $tester->getErrorOutput());
    $this->assertSame('', $tester->getDisplay());
    $this->assertSame($expected_code, $tester->getStatusCode());
    $this->assertSame($is_drush_used, File::exists(self::$sut . '/drush.json'));
  }

  public static function dataProviderDrushPrecedence(): \Iterator {
    // Only a connection to the socket gives this error, because the file of the
    // socket doesn't exist.
    $socket_error = 'No such file or directory';
    $host_error = 'Connection refused';
    $name_error = 'The database connection has no database name. Set it with the "--host",';

    yield 'nothing is set' => ['{}', [], [], TRUE, $socket_error];
    yield 'quiet' => ['{}', ['--quiet' => TRUE], [], TRUE, $socket_error];
    yield 'empty variables' => ['{}', [], ['SANITIZER_DB_HOST' => '', 'SANITIZER_DB_DATABASE' => '', 'SANITIZER_DB_PASSWORD' => ''], TRUE, $socket_error];
    yield 'only other settings in the configuration' => ['{database: {charset: utf8mb4, driver: pdo_mysql}}', [], [], TRUE, $socket_error];
    yield 'options' => ['{}', ['--host' => '127.0.0.1', '--port' => '1', '--database' => 'site'], [], FALSE, $host_error];
    yield 'variables' => ['{}', [], ['SANITIZER_DB_HOST' => '127.0.0.1', 'SANITIZER_DB_PORT' => '1', 'SANITIZER_DB_DATABASE' => 'site'], FALSE, $host_error];
    yield 'configuration' => ['{database: {host: 127.0.0.1, port: 1, name: site}}', [], [], FALSE, $host_error];
    yield 'URL in the configuration' => ['{database: {url: "mysql://user:secret@127.0.0.1:1/site"}}', [], [], FALSE, $host_error];
    yield 'only a host option' => ['{}', ['--host' => '127.0.0.1'], [], FALSE, $name_error, 2];
    yield 'only a password variable' => ['{}', [], ['SANITIZER_DB_PASSWORD' => 'secret'], FALSE, $name_error, 2];
    yield 'only a user in the configuration' => ['{database: {user: reader}}', [], [], FALSE, $name_error, 2];
    yield 'only a socket in the configuration' => ['{database: {unix_socket: /missing.sock}}', [], [], FALSE, $name_error, 2];
    yield 'refused rules' => ['{other: 1}', [], [], FALSE, 'The property other is not defined', 2];
  }

  public function testDrushInExtendedConfiguration(): void {
    $this->drushCreate(self::$sut, ['driver' => 'mysql', 'database' => 'site']);
    File::dump(self::$sut . '/base.yml', 'database: {host: 127.0.0.1, port: 1, name: site}');

    $tester = $this->runExport('{extends: base.yml}');

    $this->assertStringContainsString('Connection refused', $tester->getErrorOutput());
    $this->assertFileDoesNotExist(self::$sut . '/drush.json');
  }

  public function testDrushInCurrentDirectory(): void {
    $this->drushCreate(self::$sut . '/project', ['driver' => 'mysql', 'database' => 'site', 'unix_socket' => '/missing.sock']);
    $cwd = File::cwd();
    chdir(self::$sut . '/project');

    try {
      $tester = $this->runExport('{}');
    }
    finally {
      chdir($cwd);
    }

    $this->assertStringContainsString('No such file or directory', $tester->getErrorOutput());
    $this->assertFileExists(self::$sut . '/project/drush.json');
  }

  public function testDrushFailure(): void {
    $this->drushCreateScript(self::$sut, 'echo "drush-secret"; fwrite(STDERR, "drush-secret"); exit(1);');

    $tester = $this->runExport('{}', ['-vvv' => TRUE]);

    $this->assertStringContainsString('Drush failed with the exit code 1, so the database connection is unknown.', $tester->getErrorOutput());
    $this->assertStringNotContainsString('drush-secret', $tester->getErrorOutput() . $tester->getDisplay());
    $this->assertSame(1, $tester->getStatusCode());
  }

  public function testDrushWithoutProcessFunctions(): void {
    $this->drushCreate(self::$sut, ['driver' => 'mysql', 'database' => 'site']);
    File::dump(self::$sut . '/sanitizer.yml', '{sanitizer: {profile: site}, profiles: {site: {db: {gdpr_dump: {}}}}}');

    $this->processRun('php', ['-d', 'disable_functions=proc_open', 'bin/sanitizer', 'export', 'db', '--config=' . self::$sut . '/sanitizer.yml']);

    $this->assertSame(1, $this->processGet()->getExitCode());
    $this->assertProcessErrorOutputContains('Drush did not start or did not finish, so the database connection is unknown.');
  }

  public function testNoConnection(): void {
    $tester = $this->runExport('{}');

    $this->assertStringStartsWith('No database connection is set, and Drush is not in', $tester->getErrorOutput());

    foreach (['--host', '--port', '--user', '--database', 'SANITIZER_DB_HOST', 'SANITIZER_DB_PORT', 'SANITIZER_DB_USER', 'SANITIZER_DB_DATABASE', 'SANITIZER_DB_PASSWORD'] as $name) {
      $this->assertStringContainsString('"' . $name . '"', $tester->getErrorOutput());
    }

    $this->assertSame('', $tester->getDisplay());
    $this->assertSame(2, $tester->getStatusCode());
  }

  #[DataProvider('dataProviderExtends')]
  public function testExtends(string $rules, string $expected_error): void {
    File::dump(self::$sut . '/rules/first.yml', '{extends: base.yml, first: 1, shared: first}');
    File::dump(self::$sut . '/rules/second.yml', '{extends: first.yml, second: 1, shared: 2}');
    File::dump(self::$sut . '/rules/base.yml', 'base: 1');

    $tester = $this->runExport($rules);

    // The schema refuses the unknown keys, so the error lists what was loaded.
    preg_match_all('/The property (\S+) is not defined/', $tester->getErrorOutput(), $matches);
    $this->assertSame($expected_error, implode(' ', $matches[1]));
    $this->assertSame(2, $tester->getStatusCode());
  }

  public static function dataProviderExtends(): \Iterator {
    yield 'path from the directory of the configuration file' => ['{extends: rules/first.yml, own: 1}', 'base first shared own'];
    yield 'list' => ['{extends: [rules/base.yml, rules/second.yml]}', 'base first shared second'];
    yield 'gdpr-dump template' => ['{extends: drupal8, own: 1}', 'own'];
  }

  public function testExtendsMissingFile(): void {
    $tester = $this->runExport('{extends: rules/missing.yml}');

    $this->assertStringContainsString('/rules/missing.yml" was not found.', $tester->getErrorOutput());
    $this->assertSame(2, $tester->getStatusCode());
  }

  public function testFailedConnection(): void {
    self::envSet('SANITIZER_DB_PASSWORD', 'secret-password');
    $handler = set_error_handler(NULL);
    restore_error_handler();

    $tester = $this->runExport('{}', ['file' => self::$sut . '/dump.sql', '--host' => '127.0.0.1', '--port' => '1', '--database' => 'site']);

    $this->assertSame(1, $tester->getStatusCode());
    $this->assertSame('', $tester->getDisplay());
    $this->assertStringContainsString('Connection refused', $tester->getErrorOutput());
    $this->assertStringNotContainsString('secret-password', $tester->getErrorOutput());
    $this->assertFileDoesNotExist(self::$sut . '/dump.sql');

    $this->assertSame($handler, set_error_handler(NULL));
    restore_error_handler();
  }

  #[DataProvider('dataProviderEmptyKeyWithPreset')]
  public function testEmptyKeyWithPreset(string $rules, string $expected_path): void {
    File::dump(self::$sut . '/empty.yml', 'tables:');

    $tester = $this->runExport($rules, ['file' => self::$sut . '/dump.sql', '--database' => 'site'], 'preset: drupal');

    $this->assertStringStartsWith(sprintf('An empty key in the gdpr-dump configuration removes "%s" of the preset.', $expected_path), $tester->getErrorOutput());
    $this->assertSame(2, $tester->getStatusCode());
    $this->assertFileDoesNotExist(self::$sut . '/dump.sql');
  }

  public static function dataProviderEmptyKeyWithPreset(): \Iterator {
    yield 'all tables' => ['{tables: null}', 'tables'];
    yield 'table with converters' => ['{tables: {users_field_data: null}}', 'tables.users_field_data'];
    yield 'table without data' => ['{tables: {sessions: null}}', 'tables.sessions'];
    yield 'converters' => ['{tables: {users_field_data: {converters: null}}}', 'tables.users_field_data'];
    yield 'column' => ['{tables: {users_field_data: {converters: {mail: null}}}}', 'tables.users_field_data.converters.mail'];
    yield 'part of a converter' => ['{tables: {comment_field_data: {converters: {mail: {parameters: {if_true_converter: null}}}}}}', 'tables.comment_field_data.converters.mail.parameters.if_true_converter'];
    yield 'extended file' => ['{extends: empty.yml}', 'tables'];
    yield 'extended file, with tables added later' => ['{extends: empty.yml, tables: {customer: {truncate: true}}}', 'tables.users_field_data'];
  }

  /**
   * Run the command with a configuration file that has 1 profile.
   */
  protected function runExport(string $rules, array $arguments = [], string $preset = ''): ApplicationTester {
    File::dump(self::$sut . '/sanitizer.yml', sprintf('{sanitizer: {profile: site}, profiles: {site: {%s db: {gdpr_dump: %s}}}}', $preset === '' ? '' : $preset . ',', $rules));

    $application = new Application('1.2.3');
    $application->setAutoExit(FALSE);

    $tester = new ApplicationTester($application);
    $tester->run(['command' => 'export db', '--config' => self::$sut . '/sanitizer.yml', ...$arguments], ['capture_stderr_separately' => TRUE]);

    return $tester;
  }

}
