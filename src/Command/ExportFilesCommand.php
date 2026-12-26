<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Command;

use DrevOps\Sanitizer\Files\FilesExporter;
use DrevOps\Sanitizer\Files\FilesMap;
use DrevOps\Sanitizer\Files\FilesTarget;
use DrevOps\Sanitizer\Files\FileWalker;
use DrevOps\Sanitizer\Files\TarTarget;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Writes a sanitized copy of a files directory.
 *
 * The copy is another directory, or a tar archive on standard output.
 */
class ExportFilesCommand extends FilesCommand {

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    parent::configure();

    $this->setName('export files');
    $this->setDescription('Write a sanitized copy of a files directory');
    $this->addArgument('directory', InputArgument::OPTIONAL, 'The directory to write to. It has to be empty or new, and outside the source. Default: a tar archive on standard output');
  }

  /**
   * {@inheritdoc}
   */
  protected function executeMap(FilesMap $map, FileWalker $walker, InputInterface $input, OutputInterface $output): void {
    $directory = $input->getArgument('directory');

    $exporter = new FilesExporter();

    if (is_string($directory)) {
      $this->writeReport($output, $exporter->export($map, $walker, new FilesTarget($directory)));

      return;
    }

    $target = new TarTarget();
    $report = $exporter->export($map, $walker, $target);
    $this->writeReport($output, $report->addCount('Files that got shorter during the run, filled with zero bytes', $target->getFilledCount()));
  }

}
