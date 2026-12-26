<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Command;

use DrevOps\Sanitizer\Report\Report;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Prints errors, warnings and reports to standard error.
 */
trait ErrorOutputTrait {

  /**
   * Print an error, even with the "--quiet" option.
   */
  protected function writeError(OutputInterface $output, string $message): void {
    $this->getErrorOutput($output)->writeln(sprintf('<error>%s</error>', OutputFormatter::escape(Report::escapeLines($message))), OutputInterface::VERBOSITY_QUIET);
  }

  /**
   * Print a warning, except with the "--quiet" option.
   */
  protected function writeWarning(OutputInterface $output, string $message): void {
    $this->getErrorOutput($output)->writeln(sprintf('<comment>Warning: %s</comment>', OutputFormatter::escape(Report::escapeLines($message))));
  }

  /**
   * Print the report of a complete run, except with the "--quiet" option.
   */
  protected function writeReport(OutputInterface $output, Report $report): void {
    $this->writeWarnings($output, $report);
    $this->getErrorOutput($output)->writeln(array_map(OutputFormatter::escape(...), $report->getLines()));
  }

  /**
   * Print the warnings of a report, except with the "--quiet" option.
   */
  protected function writeWarnings(OutputInterface $output, Report $report): void {
    foreach ($report->getWarnings() as $warning) {
      $this->writeWarning($output, $warning);
    }
  }

  /**
   * Get the output that never mixes with a result on standard output.
   */
  protected function getErrorOutput(OutputInterface $output): OutputInterface {
    return $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
  }

}
