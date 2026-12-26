<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Command;

use DrevOps\Sanitizer\Dummy\DummyCache;
use DrevOps\Sanitizer\Files\FilesExporter;
use DrevOps\Sanitizer\Files\FilesMap;
use DrevOps\Sanitizer\Files\FilesTarget;
use DrevOps\Sanitizer\Files\FileWalker;
use DrevOps\Sanitizer\Files\TarTarget;
use DrevOps\Sanitizer\Input\VariableOption;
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
   * Sets the directory of the generated dummies.
   */
  protected VariableOption $cacheDirOption;

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    parent::configure();

    $this->setName('export files');
    $this->setDescription('Write a sanitized copy of a files directory');
    $this->addArgument('directory', InputArgument::OPTIONAL, 'The directory to write to. It has to be empty or new, and outside the source. Default: a tar archive on standard output');

    $this->cacheDirOption = new VariableOption('cache-dir', 'SANITIZER_CACHE_DIR', 'The directory that keeps generated dummies for later runs, outside the source and the target. Default: sanitizer in $XDG_CACHE_HOME or ~/.cache');
    $this->getDefinition()->addOption($this->cacheDirOption);
  }

  /**
   * {@inheritdoc}
   */
  protected function executeMap(FilesMap $map, FileWalker $walker, InputInterface $input, OutputInterface $output): void {
    $directory = $input->getArgument('directory');
    $cache = new DummyCache($this->resolveNotEmpty($this->cacheDirOption, $input) ?? DummyCache::getDefaultPath(), (string) $this->getApplication()?->getVersion());
    $target = is_string($directory) ? new FilesTarget($directory) : new TarTarget();
    $report = (new FilesExporter(dummyCache: $cache))->export($map, $walker, $target);
    $warning = $cache->getWarning();

    if ($warning !== NULL) {
      $this->writeWarning($output, $warning);
    }

    if ($target instanceof TarTarget) {
      $report->addCount('Files that got shorter during the run, filled with zero bytes', $target->getFilledCount());
    }

    $this->writeReport($output, $report);
  }

}
