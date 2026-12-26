<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration;

use AlexSkrypnyk\File\File;
use AlexSkrypnyk\PhpunitHelpers\Traits\EnvTrait;
use DrevOps\Sanitizer\Application;
use DrevOps\Sanitizer\Command\FilesCommand;
use DrevOps\Sanitizer\Command\ProfileCommand;
use DrevOps\Sanitizer\Files\FilesMap;
use DrevOps\Sanitizer\Files\FileWalker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * Integration test for the base class of the commands that use the files map.
 */
#[CoversClass(FilesCommand::class)]
#[CoversClass(ProfileCommand::class)]
#[Group('command')]
#[Group('files')]
final class FilesCommandTest extends IntegrationTestCase {

  use EnvTrait;

  protected const array VARIABLES = ['SANITIZER_CONFIG', 'SANITIZER_PROFILE', 'SANITIZER_FILES_EXCLUDE'];

  protected function setUp(): void {
    parent::setUp();

    self::envUnsetMultiple(self::VARIABLES);

    foreach (['a.txt', 'b.zip', 'private/c.txt'] as $name) {
      File::dump(self::$sut . '/files/' . $name, $name);
    }
  }

  protected function tearDown(): void {
    self::envUnsetMultiple(self::VARIABLES);

    parent::tearDown();
  }

  #[DataProvider('dataProviderExclude')]
  public function testExclude(array $arguments, array $variables, array $expected): void {
    self::envSetMultiple($variables);
    $tester = $this->runCommand("{'**': keep}", $arguments);

    $this->assertSame('', $tester->getErrorOutput());
    $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
    $lines = explode("\n", trim($tester->getDisplay()));
    sort($lines);
    $this->assertSame($expected, $lines);
  }

  public static function dataProviderExclude(): \Iterator {
    yield 'not set' => [[], [], ['a.txt Keep', 'b.zip Keep', 'private/c.txt Keep']];
    yield 'option' => [['--exclude' => 'private/**, *.zip'], [], ['a.txt Keep', 'b.zip Exclude', 'private/c.txt Exclude']];
    yield 'variable' => [[], ['SANITIZER_FILES_EXCLUDE' => '*.zip'], ['a.txt Keep', 'b.zip Exclude', 'private/c.txt Keep']];
    yield 'option wins over the variable' => [['--exclude' => 'a.txt'], ['SANITIZER_FILES_EXCLUDE' => '*.zip'], ['a.txt Exclude', 'b.zip Keep', 'private/c.txt Keep']];
    yield 'empty variable' => [[], ['SANITIZER_FILES_EXCLUDE' => ''], ['a.txt Keep', 'b.zip Keep', 'private/c.txt Keep']];
  }

  #[DataProvider('dataProviderError')]
  public function testError(string $map, array $arguments, int $expected_code, string $expected_error): void {
    $tester = $this->runCommand($map, $arguments);

    $this->assertStringContainsString($expected_error, $tester->getErrorOutput());
    $this->assertSame($expected_code, $tester->getStatusCode());
    $this->assertSame('', $tester->getDisplay());
  }

  public static function dataProviderError(): \Iterator {
    // The missing source shows that the map is checked before it.
    $missing = ['source' => 'missing'];
    yield 'invalid expression' => ["{'**': keep, '/(a/': keep}", $missing, 2, 'The path pattern "/(a/" is wrong'];
    yield 'unknown action' => ["{'**': keep, a.txt: kep}", $missing, 2, 'The line "a.txt" in the files map is wrong: its action is unknown.'];
    yield 'missing replacement file' => ["{'**': keep, a.txt: {file: missing.txt}}", $missing, 2, 'its replacement file does not exist'];
    yield 'empty option' => ['{}', ['--exclude' => ''] + $missing, 2, 'The "--exclude" option is empty.'];
    yield 'empty path in the option' => ['{}', ['--exclude' => 'a.txt,'] + $missing, 2, 'The "--exclude" option has an empty path.'];
    yield 'wrong path in the option' => ['{}', ['--exclude' => 'tmp/'] + $missing, 2, 'The path pattern "tmp/" is wrong'];
    yield 'missing source' => ['{}', $missing, 1, 'The source "missing" is not a directory or cannot be read.'];
  }

  /**
   * Run a command that prints the decision for each file.
   */
  protected function runCommand(string $map, array $arguments): ApplicationTester {
    File::dump(self::$sut . '/sanitizer.yml', sprintf('{sanitizer: {profile: site}, profiles: {site: {files: {map: %s}}}}', $map));

    $command = new class('check files') extends FilesCommand {

      /**
       * {@inheritdoc}
       */
      protected function executeMap(FilesMap $map, FileWalker $walker, InputInterface $input, OutputInterface $output): void {
        foreach ($walker->walk() as $path) {
          $output->writeln($path . ' ' . $map->decide($path)->action->name);
        }
      }

    };

    $application = new Application('1.2.3');
    $application->setAutoExit(FALSE);
    $application->addCommand($command);

    $tester = new ApplicationTester($application);
    $tester->run(['command' => 'check files', '--config' => self::$sut . '/sanitizer.yml', 'source' => self::$sut . '/files', ...$arguments], ['capture_stderr_separately' => TRUE]);

    return $tester;
  }

}
