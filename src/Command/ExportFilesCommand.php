<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Command;

use DrevOps\Sanitizer\Config\ConfigException;
use DrevOps\Sanitizer\Files\FilesExporter;
use DrevOps\Sanitizer\Files\FilesMap;
use DrevOps\Sanitizer\Files\FilesTarget;
use DrevOps\Sanitizer\Files\FileWalker;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Writes a sanitized copy of a files directory to another directory.
 */
class ExportFilesCommand extends FilesCommand {

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    parent::configure();

    $this->setName('export files');
    $this->setDescription('Write a sanitized copy of a files directory');
    $this->addArgument('directory', InputArgument::OPTIONAL, 'The directory to write to. It has to be empty or new, and outside the source');
  }

  /**
   * {@inheritdoc}
   */
  protected function executeMap(FilesMap $map, FileWalker $walker, InputInterface $input, OutputInterface $output): void {
    $directory = $input->getArgument('directory');

    if (!is_string($directory)) {
      throw new ConfigException('No target directory is set. Name one after the source, because writing to standard output is not built yet.');
    }

    $this->writeReport($output, (new FilesExporter())->export($map, $walker, new FilesTarget($directory)));
  }

}
