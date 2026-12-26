<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Command;

use DrevOps\Sanitizer\Files\Action;
use DrevOps\Sanitizer\Files\FilesCounts;
use DrevOps\Sanitizer\Files\FilesMap;
use DrevOps\Sanitizer\Files\FileWalker;
use DrevOps\Sanitizer\Report\Report;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Shows what happens to each file of a directory, without writing a copy.
 */
class CheckFilesCommand extends FilesCommand {

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    parent::configure();

    $this->setName('check files');
    $this->setDescription('Show which files would be kept or replaced');
  }

  /**
   * {@inheritdoc}
   */
  protected function executeMap(FilesMap $map, FileWalker $walker, InputInterface $input, OutputInterface $output): void {
    $counts = new FilesCounts();
    $root = $walker->getRoot();
    $unmatched = $map->getRules();

    foreach ($walker->walk() as $path) {
      $decision = $map->decide($path);
      $counts->add($decision->action, $decision->action === Action::Keep ? @lstat($root . '/' . $path) : FALSE);

      foreach ($unmatched as $index => $rule) {
        // A line that PHP can't compare with the path can decide too.
        if ($rule->pattern->matches($path) !== FALSE) {
          unset($unmatched[$index]);
        }
      }

      // Tabs in the names are escaped, so a name can't add a column.
      $columns = [strtolower($decision->action->name), $path, $decision->rule ?? '(no line)'];
      $output->writeln(implode("\t", array_map(Report::escapeControls(...), $columns)), OutputInterface::OUTPUT_RAW);
    }

    $names = [];

    foreach ($unmatched as $rule) {
      $names[(string) $rule->decision->rule] = [];
    }

    $report = $counts->createReport($walker)->addNames('Lines that match no file', $names);

    $output->writeln(['', ...$report->getLines()], OutputInterface::OUTPUT_RAW);
    $this->writeWarnings($output, $report);
  }

}
