<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Functional;

use AlexSkrypnyk\File\File;
use AlexSkrypnyk\PhpunitHelpers\Traits\EnvTrait;
use DrevOps\Sanitizer\Application;
use DrevOps\Sanitizer\Command\ExportDbCommand;
use DrevOps\Sanitizer\Database\DatabaseExporter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * Functional test for the "export db" command without a database.
 */
#[CoversClass(ExportDbCommand::class)]
#[CoversClass(DatabaseExporter::class)]
#[Group('command')]
final class ExportDbCommandTest extends FunctionalTestCase {

  use EnvTrait;

  protected const array VARIABLES = [
    'SANITIZER_CONFIG',
    'SANITIZER_PROFILE',
    'SANITIZER_DB_HOST',
    'SANITIZER_DB_PORT',
    'SANITIZER_DB_USER',
    'SANITIZER_DB_PASSWORD',
    'SANITIZER_DB_DATABASE',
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
    yield 'empty host' => ['{}', ['--host' => ''], 'The "--host" option is empty.'];
    yield 'empty database' => ['{}', ['--database' => ''], 'The "--database" option is empty.'];
    yield 'text as a port' => ['{}', ['--port' => 'abc'], 'The database port "abc" is not a number from 1 to 65535.'];
    yield 'port out of range' => ['{}', ['--port' => '65536'], 'The database port "65536" is not a number from 1 to 65535.'];
    yield 'no database name' => ['{}', [], 'Missing database name.'];
    yield 'unknown key' => ['{other: 1}', [], $schema_error . 'The property other is not defined and the definition does not allow additional properties'];
    yield 'text as the dump section' => ['{dump: text}', [], $schema_error . '[dump] String value found, but an object is required'];
    yield 'empty database section' => ['{database: null}', [], $schema_error . '[database] NULL value found, but an object is required'];
    yield 'missing placeholder variable' => ['{database: {name: "%env(SANITIZER_TEST_MISSING)%"}}', [], 'The environment variable "SANITIZER_TEST_MISSING" is not defined.'];
    yield 'invalid URL' => ['{database: {url: "mysql//user:secret@localhost/name"}}', [], 'The value "***" is not a valid database URL.'];
    yield 'number in extends' => ['{extends: [1]}', [], '"extends" in the gdpr-dump configuration must be a path or a list of paths.'];
    yield 'empty extends' => ['{extends: ""}', [], '"extends" in the gdpr-dump configuration must be a path or a list of paths.'];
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

  public function testPreset(): void {
    $tester = $this->runExport('{}', ['file' => self::$sut . '/dump.sql'], 'preset: drupal');

    $this->assertSame('The preset "drupal" of the profile "site" is not built yet, so "export db" cannot use it.', trim($tester->getErrorOutput()));
    $this->assertSame(2, $tester->getStatusCode());
    $this->assertFileDoesNotExist(self::$sut . '/dump.sql');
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
