<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration;

use DrevOps\Sanitizer\Application;
use DrevOps\Sanitizer\Command\UnbuiltCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Integration test for the application entry point.
 */
#[CoversClass(Application::class)]
#[CoversClass(UnbuiltCommand::class)]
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

  #[DataProvider('dataProviderUnbuiltCommand')]
  public function testUnbuiltCommand(array $arguments, string $expected_name): void {
    $this->runSanitizer($arguments);

    $this->assertSame(1, $this->processGet()->getExitCode());
    $this->assertSame('', $this->processGet()->getOutput());
    $this->assertProcessErrorOutputContainsOrNot(sprintf('+ The "%s" command is not built yet.', $expected_name));
  }

  public static function dataProviderUnbuiltCommand(): \Iterator {
    yield 'check files' => [['check', 'files'], 'check files'];
    yield 'arguments' => [['check', 'files', 'source', 'target'], 'check files'];
    yield 'options' => [['check', 'files', '--exclude=tmp', '--profile', 'site', 'source'], 'check files'];
    yield 'option before the name' => [['--profile=site', 'check', 'files'], 'check files'];
    yield 'arguments that repeat a command name' => [['check', 'files', 'export', 'db'], 'check files'];
    yield 'name as a single argument' => [['check files'], 'check files'];
    yield 'quiet' => [['check', 'files', '--quiet'], 'check files'];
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
