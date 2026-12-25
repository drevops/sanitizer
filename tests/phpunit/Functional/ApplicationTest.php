<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Functional;

use DrevOps\Sanitizer\Application;
use DrevOps\Sanitizer\Command\UnbuiltCommand;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * Functional test for the application entry point.
 */
#[CoversClass(Application::class)]
#[CoversClass(UnbuiltCommand::class)]
#[Group('command')]
final class ApplicationTest extends TestCase {

  #[DataProvider('dataProviderList')]
  public function testList(array $arguments): void {
    $process = $this->runSanitizer($arguments);

    $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());

    preg_match_all('/^  (\S+(?: \S+)?)  +\S/m', explode('Available commands:', $process->getOutput())[1] ?? '', $matches);
    $this->assertSame(['check db', 'check files', 'completion', 'export db', 'export files', 'help', 'list'], $matches[1]);
  }

  public static function dataProviderList(): \Iterator {
    yield 'list command' => [['list']];
    yield 'no command' => [[]];
  }

  #[DataProvider('dataProviderUnbuiltCommand')]
  public function testUnbuiltCommand(array $arguments, string $expected_name): void {
    $process = $this->runSanitizer($arguments);

    $this->assertSame(1, $process->getExitCode());
    $this->assertSame('', $process->getOutput());
    $this->assertSame(sprintf('The "%s" command is not built yet.', $expected_name), trim($process->getErrorOutput()));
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

  #[DataProvider('dataProviderHelp')]
  public function testHelp(array $arguments): void {
    $process = $this->runSanitizer($arguments);

    $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
    $this->assertStringContainsString('Write a sanitized database dump', $process->getOutput());
    $this->assertStringContainsString('export db', $process->getOutput());
  }

  public static function dataProviderHelp(): \Iterator {
    yield 'help command' => [['help', 'export', 'db']];
    yield 'help option' => [['export', 'db', '--help']];
  }

  #[DataProvider('dataProviderInvalidName')]
  public function testInvalidName(array $arguments, string $expected_error): void {
    $process = $this->runSanitizer($arguments);

    $this->assertSame(1, $process->getExitCode());
    $this->assertSame('', $process->getOutput());
    $this->assertStringContainsString($expected_error, $process->getErrorOutput());
  }

  public static function dataProviderInvalidName(): \Iterator {
    yield 'first word only' => [['export'], 'Command "export" is ambiguous.'];
    yield 'unknown second word' => [['export', 'cache'], 'Command "export" is ambiguous.'];
    yield 'unknown command' => [['import', 'db'], 'Command "import" is not defined.'];
  }

  /**
   * Run the entry point as a separate process.
   */
  protected function runSanitizer(array $arguments): Process {
    $process = new Process([PHP_BINARY, dirname(__DIR__, 3) . '/bin/sanitizer', '--no-interaction', ...$arguments]);
    $process->run();

    return $process;
  }

}
