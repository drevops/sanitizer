<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer;

use DrevOps\Sanitizer\Command\ExportDbCommand;
use DrevOps\Sanitizer\Command\UnbuiltCommand;
use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Sanitizer console application.
 *
 * Supports command names of 2 words, such as "export db".
 */
class Application extends ConsoleApplication {

  public function __construct(string $version = 'UNKNOWN') {
    parent::__construct('Sanitizer', $version);
  }

  /**
   * {@inheritdoc}
   */
  public function run(?InputInterface $input = NULL, ?OutputInterface $output = NULL): int {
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
  protected function getDefaultCommands(): array {
    return [
      ...parent::getDefaultCommands(),
      new ExportDbCommand(),
      new UnbuiltCommand('export files', 'Write a sanitized copy of a files directory'),
      new UnbuiltCommand('check db', 'Check the rules against the database'),
      new UnbuiltCommand('check files', 'Show which files would be kept or replaced'),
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
