<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer;

use DrevOps\Sanitizer\Command\CheckDbCommand;
use DrevOps\Sanitizer\Command\CheckFilesCommand;
use DrevOps\Sanitizer\Command\ExportDbCommand;
use DrevOps\Sanitizer\Command\ExportFilesCommand;
use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\ExceptionInterface;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Sanitizer console application.
 *
 * Supports command names of 2 words, such as "export db". A wrong command name,
 * option or argument ends the run with the exit code Command::INVALID.
 */
class Application extends ConsoleApplication {

  /**
   * Whether the run has got to a command.
   */
  protected bool $hasCommand = FALSE;

  public function __construct(string $version = 'UNKNOWN') {
    parent::__construct('Sanitizer', $version);
  }

  /**
   * {@inheritdoc}
   */
  public function run(?InputInterface $input = NULL, ?OutputInterface $output = NULL): int {
    $this->hasCommand = FALSE;
    $input ??= new ArgvInput();

    if ($input instanceof ArgvInput) {
      $joined_input = new ArgvInput(['', ...$this->joinCommandName($input->getRawTokens())]);
      $joined_input->setInteractive($input->isInteractive());
      $joined_input->setStream($input->getStream());
      $input = $joined_input;
    }

    return parent::run($input, $output);
  }

  /**
   * {@inheritdoc}
   */
  public function doRun(InputInterface $input, OutputInterface $output): int {
    try {
      $code = parent::doRun($input, $output);
    }
    catch (ExceptionInterface $exception) {
      // The parent class uses the code of an exception as the exit code.
      (new \ReflectionProperty(\Exception::class, 'code'))->setValue($exception, Command::INVALID);

      throw $exception;
    }

    // For a name with 1 similar command, the parent class asks whether to run
    // that command. It returns Command::FAILURE when the answer is no.
    return $code === Command::FAILURE && !$this->hasCommand ? Command::INVALID : $code;
  }

  /**
   * {@inheritdoc}
   */
  protected function doRunCommand(Command $command, InputInterface $input, OutputInterface $output): int {
    $this->hasCommand = TRUE;

    return parent::doRunCommand($command, $input, $output);
  }

  /**
   * {@inheritdoc}
   */
  protected function getDefaultCommands(): array {
    return [
      ...parent::getDefaultCommands(),
      new ExportDbCommand(),
      new ExportFilesCommand(),
      new CheckDbCommand(),
      new CheckFilesCommand(),
    ];
  }

  /**
   * Join the 2 words of a command name into a single token.
   *
   * Symfony Console reads the command name from a single token. Only the first
   * matching pair is joined, so later arguments can repeat a command name.
   *
   * @param list<string> $tokens
   *   The command-line tokens, without the script name.
   *
   * @return list<string>
   *   The tokens with the command name joined.
   */
  protected function joinCommandName(array $tokens): array {
    foreach ($tokens as $index => $token) {
      // The "help" command takes another command's name as its argument.
      $is_complete = $token !== 'help' && $this->has($token);

      if ($token === '--' || $is_complete || !isset($tokens[$index + 1])) {
        break;
      }

      $name = $token . ' ' . $tokens[$index + 1];

      if ($this->has($name)) {
        array_splice($tokens, $index, 2, [$name]);
        break;
      }
    }

    return $tokens;
  }

}
