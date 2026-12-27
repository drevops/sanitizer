<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Unit;

use AlexSkrypnyk\PhpunitHelpers\UnitTestCase;
use DrevOps\Sanitizer\Application;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Unit test for the Application class.
 */
#[CoversClass(Application::class)]
#[Group('command')]
final class ApplicationTest extends UnitTestCase {

  #[DataProvider('dataProviderRun')]
  public function testRun(InputInterface $input, int $expected_code, string $expected_output): void {
    $output = new BufferedOutput();

    $this->assertSame($expected_code, $this->createApplication()->run($input, $output));
    $this->assertStringContainsString($expected_output, $output->fetch());
  }

  public static function dataProviderRun(): \Iterator {
    yield 'version' => [new ArgvInput(['sanitizer', '--version']), Command::SUCCESS, 'Sanitizer 1.2.3'];
    yield 'name in 2 tokens' => [new ArgvInput(['sanitizer', 'check', 'files']), Command::INVALID, 'Not enough arguments (missing: "source").'];
    yield 'name in array input' => [new ArrayInput(['command' => 'check files']), Command::INVALID, 'Not enough arguments (missing: "source").'];
    yield 'name after the end of options' => [new ArgvInput(['sanitizer', 'help', '--', 'export', 'db']), Command::INVALID, 'Command "export" is ambiguous.'];
  }

  public function testRunWithoutInput(): void {
    $argv = $_SERVER['argv'] ?? [];
    $_SERVER['argv'] = ['sanitizer', 'export', 'files'];
    $output = new BufferedOutput();

    try {
      $code = $this->createApplication()->run(NULL, $output);
    }
    finally {
      $_SERVER['argv'] = $argv;
    }

    $this->assertSame(Command::INVALID, $code);
    $this->assertStringContainsString('Not enough arguments (missing: "source").', $output->fetch());
  }

  #[DataProvider('dataProviderRunAsksAboutSimilarName')]
  public function testRunAsksAboutSimilarName(string $answer, int $expected_code): void {
    $application = $this->createApplication();
    $command = new Command('export db');
    $command->setCode(static fn(): int => Command::FAILURE);
    $application->addCommand($command);

    $stream = fopen('php://memory', 'r+');
    $this->assertIsResource($stream);
    fwrite($stream, $answer);
    rewind($stream);

    $input = new ArgvInput(['sanitizer', 'exportdb']);
    $input->setStream($stream);
    $output = new BufferedOutput();

    $this->assertSame($expected_code, $application->run($input, $output));
    $this->assertStringContainsString('Do you want to run "export db" instead?', $output->fetch());
  }

  public static function dataProviderRunAsksAboutSimilarName(): \Iterator {
    yield 'refused' => ["no\n", Command::INVALID];
    yield 'no answer' => ['', Command::INVALID];
    yield 'accepted, the command fails' => ["yes\n", Command::FAILURE];
  }

  public function testRunTwice(): void {
    $application = $this->createApplication();

    $this->assertSame(Command::INVALID, $application->run(new ArgvInput(['sanitizer', 'import']), new BufferedOutput()));
    $this->assertSame(Command::SUCCESS, $application->run(new ArgvInput(['sanitizer', '--version']), new BufferedOutput()));

    $command = new Command('export db');
    $command->setCode(static fn(): int => Command::FAILURE);
    $application->addCommand($command);

    $this->assertSame(Command::FAILURE, $application->run(new ArgvInput(['sanitizer', 'export', 'db']), new BufferedOutput()));
  }

  public function testRunCompletesPartOfName(): void {
    $output = new BufferedOutput();

    $this->assertSame(Command::SUCCESS, $this->createApplication()->run(new ArgvInput(['sanitizer', '_complete', '-sbash', '-c1', '-a1', '-isanitizer', '-iexpo']), $output));
    $this->assertStringContainsString('export db', $output->fetch());
  }

  public function testRunKeepsCodeOfFailedCommand(): void {
    $application = $this->createApplication();
    $command = new Command('export db');
    $command->setCode(static fn(): int => throw new \RuntimeException('The command failed.'));
    $application->addCommand($command);
    $output = new BufferedOutput();

    $this->assertSame(Command::FAILURE, $application->run(new ArgvInput(['sanitizer', 'export', 'db']), $output));
    $this->assertStringContainsString('The command failed.', $output->fetch());
  }

  #[DataProvider('dataProviderRunPassesArgumentsToCommand')]
  public function testRunPassesArgumentsToCommand(array $arguments, string $expected_output): void {
    $application = $this->createApplication();
    $command = new Command('export db');
    $command->addArgument('file');
    $command->addOption('host', NULL, InputOption::VALUE_REQUIRED);
    $command->setCode(static function (InputInterface $input, OutputInterface $output): int {
      $output->writeln(json_encode([$input->getArgument('file'), $input->getOption('host')], JSON_THROW_ON_ERROR));

      return Command::SUCCESS;
    });
    $application->addCommand($command);
    $output = new BufferedOutput();

    $this->assertSame(Command::SUCCESS, $application->run(new ArgvInput(['sanitizer', ...array_values($arguments)]), $output));
    $this->assertSame($expected_output, trim($output->fetch()));
  }

  public static function dataProviderRunPassesArgumentsToCommand(): \Iterator {
    yield 'name in 2 tokens' => [['export', 'db', '--host', 'localhost', 'dump.sql'], '["dump.sql","localhost"]'];
    yield 'values that spell a command name' => [['export', 'db', '--host', 'check', 'files'], '["files","check"]'];
    yield 'name in 1 token, values that spell a command name' => [['export db', '--host', 'check', 'files'], '["files","check"]'];
  }

  public function testRunKeepsInputSettings(): void {
    $input = new ArgvInput(['sanitizer', 'export', 'db']);
    $input->setInteractive(FALSE);
    $input->setStream(STDIN);

    $application = $this->createApplication();
    $command = new Command('export db');
    $command->setCode(function (InputInterface $input): int {
      $this->assertInstanceOf(ArgvInput::class, $input);
      $this->assertFalse($input->isInteractive());
      $this->assertSame(STDIN, $input->getStream());

      return Command::SUCCESS;
    });
    $application->addCommand($command);

    $this->assertSame(Command::SUCCESS, $application->run($input, new BufferedOutput()));
  }

  protected function createApplication(): Application {
    $application = new Application('1.2.3');
    $application->setAutoExit(FALSE);

    return $application;
  }

}
