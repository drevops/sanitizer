<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration;

use AlexSkrypnyk\File\File;
use AlexSkrypnyk\PhpunitHelpers\Traits\EnvTrait;
use DrevOps\Sanitizer\Application;
use DrevOps\Sanitizer\Command\CheckDbCommand;
use DrevOps\Sanitizer\Command\DatabaseCommand;
use DrevOps\Sanitizer\Database\DatabaseExporter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * Integration test for the "check db" command without a database.
 */
#[CoversClass(CheckDbCommand::class)]
#[CoversClass(DatabaseCommand::class)]
#[CoversClass(DatabaseExporter::class)]
#[Group('command')]
final class CheckDbCommandTest extends IntegrationTestCase {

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
    self::envSet('SANITIZER_DB_PASSWORD', 'secret-password');
  }

  protected function tearDown(): void {
    self::envUnsetMultiple(self::VARIABLES);

    parent::tearDown();
  }

  #[DataProvider('dataProviderFailure')]
  public function testFailure(string $profile, array $arguments, int $expected_code, string $expected_error): void {
    File::dump(self::$sut . '/sanitizer.yml', sprintf('{sanitizer: {profile: site}, profiles: {site: %s}}', $profile));

    $application = new Application('1.2.3');
    $application->setAutoExit(FALSE);
    $tester = new ApplicationTester($application);
    $tester->run(['command' => 'check db', '--config' => self::$sut . '/sanitizer.yml', ...$arguments], ['capture_stderr_separately' => TRUE]);

    $this->assertStringContainsString($expected_error, $tester->getErrorOutput());
    $this->assertStringNotContainsString('secret-password', $tester->getErrorOutput());
    $this->assertSame('', $tester->getDisplay());
    $this->assertSame($expected_code, $tester->getStatusCode());
  }

  public static function dataProviderFailure(): \Iterator {
    $connection = ['--host' => '127.0.0.1', '--port' => '1', '--database' => 'site'];

    yield 'failed connection' => ['{db: {}}', $connection, 1, 'Connection refused'];
    yield 'unknown key' => ['{db: {other: 1}}', $connection, 2, 'Unknown key "other" in "profiles.site.db". Known keys: tables.'];
    yield 'rules of gdpr-dump' => ['{db: {gdpr_dump: {}}}', $connection, 2, '"gdpr_dump" is a key of gdpr-dump. Write the rules under "tables".'];
    yield 'wrong rule' => ['{db: {tables: {log: {columns: {message: other}}}}}', $connection, 2, 'Unknown replacement "other" in "profiles.site.db.tables.log.columns.message".'];
    yield 'no database name' => ['{db: {}}', ['--host' => '127.0.0.1'], 2, 'The database connection has no database name.'];
    yield 'empty option' => ['{db: {}}', ['--host' => ''], 2, 'The "--host" option is empty.'];
    yield 'empty structure tables' => ['{db: {}}', ['--structure-tables' => ''], 2, 'The "--structure-tables" option is empty.'];
    yield 'empty name in excluded tables' => ['{db: {}}', ['--exclude-tables' => 'log,'], 2, 'The "--exclude-tables" option has an empty table name.'];
  }

}
