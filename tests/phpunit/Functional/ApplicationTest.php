<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Functional;

use AlexSkrypnyk\File\File;
use DrevOps\Sanitizer\Application;
use DrevOps\Sanitizer\Command\UnbuiltCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Functional test for the application entry point.
 */
#[CoversClass(Application::class)]
#[CoversClass(UnbuiltCommand::class)]
#[Group('command')]
final class ApplicationTest extends FunctionalTestCase {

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

  #[DataProvider('dataProviderUnbuiltCommand')]
  public function testUnbuiltCommand(array $arguments, string $expected_name): void {
    $this->runSanitizer($arguments);

    $this->assertSame(1, $this->processGet()->getExitCode());
    $this->assertSame('', $this->processGet()->getOutput());
    $this->assertProcessErrorOutputContainsOrNot(sprintf('+ The "%s" command is not built yet.', $expected_name));
  }

  public static function dataProviderUnbuiltCommand(): \Iterator {
    yield 'export db' => [['export', 'db'], 'export db'];
    yield 'export files' => [['export', 'files'], 'export files'];
    yield 'check db' => [['check', 'db'], 'check db'];
    yield 'check files' => [['check', 'files'], 'check files'];
    yield 'arguments' => [['export', 'files', 'source', 'target'], 'export files'];
    yield 'options' => [['export', 'db', '--host=localhost', '--profile', 'site', 'dump.sql'], 'export db'];
    yield 'option before the name' => [['--profile=site', 'export', 'db'], 'export db'];
    yield 'arguments that repeat a command name' => [['export', 'files', 'check', 'db'], 'export files'];
    yield 'name as a single argument' => [['export db'], 'export db'];
    yield 'quiet' => [['export', 'db', '--quiet'], 'export db'];
  }

  public function testUnbuiltCommandLeavesFilesUnchanged(): void {
    $source = File::mkdir(self::$sut . '/source');
    File::dump($source . '/private/report.txt', 'Original content');

    $this->runSanitizer(['export', 'files', $source, self::$sut . '/target']);
    $this->assertProcessFailed();

    $this->runSanitizer(['export', 'files', $source, '--in-place']);
    $this->assertProcessFailed();

    $this->runSanitizer(['export', 'db', self::$sut . '/dump.sql']);
    $this->assertProcessFailed();

    $this->assertFilesDoNotExist(self::$sut, ['target', 'dump.sql']);
    $this->assertCount(1, File::scandir(self::$sut));
    $this->assertFileContainsString($source . '/private/report.txt', 'Original content');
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

  #[DataProvider('dataProviderInvalidName')]
  public function testInvalidName(array $arguments, string $expected_error): void {
    $this->runSanitizer($arguments);

    $this->assertSame(1, $this->processGet()->getExitCode());
    $this->assertSame('', $this->processGet()->getOutput());
    $this->assertProcessErrorOutputContains($expected_error);
  }

  public static function dataProviderInvalidName(): \Iterator {
    yield 'first word only' => [['export'], 'Command "export" is ambiguous.'];
    yield 'unknown second word' => [['export', 'cache'], 'Command "export" is ambiguous.'];
    yield 'unknown command' => [['import', 'db'], 'Command "import" is not defined.'];
  }

}
