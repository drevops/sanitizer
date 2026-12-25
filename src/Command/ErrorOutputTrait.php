<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Command;

use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Prints errors to standard error.
 */
trait ErrorOutputTrait {

  /**
   * Print an error, even with the "--quiet" option.
   */
  protected function writeError(OutputInterface $output, string $message): void {
    $error_output = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;

    $error_output->writeln(sprintf('<error>%s</error>', OutputFormatter::escape($message)), OutputInterface::VERBOSITY_QUIET);
  }

}
