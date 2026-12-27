<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration;

use AlexSkrypnyk\File\File;
use DrevOps\Sanitizer\Application;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Integration test for the application entry point.
 */
#[CoversClass(Application::class)]
#[Group('command')]
final class ApplicationTest extends IntegrationTestCase {

  #[DataProvider('dataProviderList')]
  public function testList(array $arguments): void {
    $this->runSanitizer($arguments);

    $this->assertProcessSuccessful();

    preg_match_all('/^  (\S+(?: \S+)?)  +\S/m', explode('Available commands:', $this->processGet()->getOutput())[1] ?? '', $matches);
    $this->assertSame(['check db', 'check files', 'completion', 'export db', 'export files', 'help', 'list'], $matches[1]);
  }

  public static function dataProviderList(): \Iterator {
    yield 'list command' => [['list']];
    yield 'no command' => [[]];
  }

  #[DataProvider('dataProviderHelp')]
  public function testHelp(array $arguments): void {
    $this->runSanitizer($arguments);

    $this->assertProcessSuccessful();
    $this->assertProcessOutputContains(['Write a sanitized database dump', 'export db']);
  }

  public static function dataProviderHelp(): \Iterator {
    yield 'help command' => [['help', 'export', 'db']];
    yield 'help option' => [['export', 'db', '--help']];
  }

  public function testTracesHaveNoArguments(): void {
    File::dump(self::$sut . '/prepend.php', "<?php\nregister_shutdown_function(static fn() => fwrite(STDERR, 'ignored: ' . ini_get('zend.exception_ignore_args')));\n");

    $this->processRun('php', ['-d', 'auto_prepend_file=' . self::$sut . '/prepend.php', '-d', 'zend.exception_ignore_args=0', 'bin/sanitizer', 'list']);

    $this->assertProcessSuccessful();
    $this->assertProcessErrorOutputContains('ignored: 1');
  }

  #[DataProvider('dataProviderAutoloader')]
  public function testAutoloader(bool $has_own, string $expected): void {
    $directory = self::$sut . '/first/second';
    File::copy('bin/sanitizer', $directory . '/bin/sanitizer');
    $code = "<?php\nnamespace DrevOps\\Sanitizer;\nclass Application {\n  public function run(): void {\n    echo '%s';\n  }\n}\n";
    File::dump(self::$sut . '/autoload.php', sprintf($code, 'outer'));

    if ($has_own) {
      File::dump($directory . '/vendor/autoload.php', sprintf($code, 'own'));
    }

    $this->processRun('php', [$directory . '/bin/sanitizer']);

    $this->assertProcessSuccessful();
    $this->assertSame($expected, $this->processGet()->getOutput());
  }

  public static function dataProviderAutoloader(): \Iterator {
    yield 'checkout' => [TRUE, 'own'];
    yield 'installed package' => [FALSE, 'outer'];
  }

  #[DataProvider('dataProviderInvalidInput')]
  public function testInvalidInput(array $arguments, string $expected_error): void {
    $this->runSanitizer($arguments);

    $this->assertSame(2, $this->processGet()->getExitCode());
    $this->assertSame('', $this->processGet()->getOutput());
    $this->assertProcessErrorOutputContains($expected_error);
  }

  public static function dataProviderInvalidInput(): \Iterator {
    yield 'first word only' => [['export'], 'Command "export" is ambiguous.'];
    yield 'unknown second word' => [['export', 'cache'], 'Command "export" is ambiguous.'];
    yield 'unknown command' => [['import', 'db'], 'Command "import" is not defined.'];
    yield 'similar command' => [['exportdb'], 'Command "exportdb" is not defined.'];
    yield 'help of an unknown command' => [['help', 'import'], 'Command "import" is not defined.'];
    yield 'unknown option of export db' => [['export', 'db', '--confg=a.yml'], 'The "--confg" option does not exist.'];
    yield 'unknown option of check db' => [['check', 'db', '--confg=a.yml'], 'The "--confg" option does not exist.'];
    yield 'unknown option of export files' => [['export', 'files', 'files', '--confg=a.yml'], 'The "--confg" option does not exist.'];
    yield 'unknown option of check files' => [['check', 'files', 'files', '--confg=a.yml'], 'The "--confg" option does not exist.'];
    yield 'unknown option before the name' => [['--confg=a.yml', 'check', 'db'], 'The "--confg" option does not exist.'];
    yield 'unknown short option' => [['check', 'db', '-x'], 'The "-x" option does not exist.'];
    yield 'option without its value' => [['check', 'db', '--config'], 'The "--config" option requires a value.'];
    yield 'missing argument of export files' => [['export', 'files'], 'Not enough arguments (missing: "source").'];
    yield 'missing argument of check files' => [['check', 'files'], 'Not enough arguments (missing: "source").'];
    yield 'extra argument' => [['check', 'db', 'dump.sql'], 'No arguments expected for "check db" command, got "dump.sql".'];
  }

}
