<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration;

use AlexSkrypnyk\File\File;
use AlexSkrypnyk\PhpunitHelpers\Traits\EnvTrait;
use DrevOps\Sanitizer\Application;
use DrevOps\Sanitizer\Command\DatabaseCommand;
use DrevOps\Sanitizer\Command\ExportDbCommand;
use DrevOps\Sanitizer\Database\DatabaseExporter;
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
    'SANITIZER_DB_SOCKET',
    'SANITIZER_DB_SSL_CA',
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
    yield 'empty file' => ['{}', ['file' => ''], 'The path to the dump file is empty.'];
    yield 'URL as the file' => ['{}', ['file' => 'php://stdout'], 'The dump file "php://stdout" is a URL, not a path.'];
    yield 'empty host' => ['{}', ['--host' => ''], 'The "--host" option is empty.'];
    yield 'empty database' => ['{}', ['--database' => ''], 'The "--database" option is empty.'];
    yield 'empty structure tables' => ['{}', ['--structure-tables' => ''], 'The "--structure-tables" option is empty.'];
    yield 'empty excluded tables' => ['{}', ['--exclude-tables' => ''], 'The "--exclude-tables" option is empty.'];
    yield 'empty name in structure tables' => ['{}', ['--structure-tables' => 'log,,cache'], 'The "--structure-tables" option has an empty table name.'];
    yield 'empty name in excluded tables' => ['{}', ['--exclude-tables' => 'log, '], 'The "--exclude-tables" option has an empty table name.'];
    yield 'text as a port' => ['{}', ['--port' => 'abc'], 'The database port "abc" is not a number from 1 to 65535.'];
    yield 'port out of range' => ['{}', ['--port' => '65536'], 'The database port "65536" is not a number from 1 to 65535.'];
    yield 'socket and host' => ['{}', ['--socket' => '/a.sock', '--host' => 'localhost', '--database' => 'site'], 'The database connection has both a socket and a host or port. Set only one of them.'];
    yield 'socket and port' => ['{}', ['--socket' => '/a.sock', '--port' => '3306', '--database' => 'site'], 'The database connection has both a socket and a host or port. Set only one of them.'];
    yield 'empty socket' => ['{}', ['--socket' => ''], 'The "--socket" option is empty.'];
    yield 'empty certificate' => ['{}', ['--ssl-ca' => ''], 'The "--ssl-ca" option is empty.'];
    yield 'missing certificate' => ['{}', ['--ssl-ca' => '/missing.pem', '--database' => 'site'], 'The CA certificate "/missing.pem" does not exist.'];
    yield 'unknown key' => ['{other: 1}', [], 'Unknown key "other" in "profiles.site.db". Known keys: tables.'];
    yield 'rules of gdpr-dump' => ['{gdpr_dump: {tables: {}}}', [], 'Unknown key "gdpr_dump" in "profiles.site.db". Known keys: tables. "gdpr_dump" is a key of gdpr-dump. Write the rules under "tables".'];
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
    yield 'options' => ['{}', ['--host' => '127.0.0.1', '--port' => '1', '--database' => 'site'], [], FALSE, $host_error];
    yield 'variables' => ['{}', [], ['SANITIZER_DB_HOST' => '127.0.0.1', 'SANITIZER_DB_PORT' => '1', 'SANITIZER_DB_DATABASE' => 'site'], FALSE, $host_error];
    yield 'socket option' => ['{}', ['--socket' => '/missing.sock', '--database' => 'site'], [], FALSE, $socket_error];
    yield 'socket variable' => ['{}', [], ['SANITIZER_DB_SOCKET' => '/missing.sock', 'SANITIZER_DB_DATABASE' => 'site'], FALSE, $socket_error];
    yield 'only a host option' => ['{}', ['--host' => '127.0.0.1'], [], FALSE, $name_error, 2];
    yield 'only a password variable' => ['{}', [], ['SANITIZER_DB_PASSWORD' => 'secret'], FALSE, $name_error, 2];
    yield 'only a certificate' => ['{}', ['--ssl-ca' => __FILE__], [], FALSE, $name_error, 2];
    yield 'refused rules' => ['{other: 1}', [], [], FALSE, 'Unknown key "other"', 2];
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
    File::dump(self::$sut . '/sanitizer.yml', '{sanitizer: {profile: site}, profiles: {site: {db: {}}}}');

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

  public function testControlCharactersInError(): void {
    $tester = $this->runExport('{}', ['--config' => self::$sut . "/a\e[2J.yml"]);

    $this->assertStringContainsString('/a\x1B[2J.yml', $tester->getErrorOutput());
    $this->assertStringNotContainsString("\e", $tester->getErrorOutput());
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

  /**
   * Run the command with a configuration file that has 1 profile.
   */
  protected function runExport(string $rules, array $arguments = []): ApplicationTester {
    File::dump(self::$sut . '/sanitizer.yml', sprintf('{sanitizer: {profile: site}, profiles: {site: {db: %s}}}', $rules));

    $application = new Application('1.2.3');
    $application->setAutoExit(FALSE);

    $tester = new ApplicationTester($application);
    $tester->run(['command' => 'export db', '--config' => self::$sut . '/sanitizer.yml', ...$arguments], ['capture_stderr_separately' => TRUE]);

    return $tester;
  }

}
