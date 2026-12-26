<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Command;

use DrevOps\Sanitizer\Config\ConfigException;
use DrevOps\Sanitizer\Dummy\DummyCache;
use DrevOps\Sanitizer\Files\DirectoryPath;
use DrevOps\Sanitizer\Files\FilesExporter;
use DrevOps\Sanitizer\Files\FilesMap;
use DrevOps\Sanitizer\Files\FilesTarget;
use DrevOps\Sanitizer\Files\FileWalker;
use DrevOps\Sanitizer\Files\TarTarget;
use DrevOps\Sanitizer\Input\VariableFlag;
use DrevOps\Sanitizer\Input\VariableOption;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Writes a sanitized copy of a files directory, or sanitizes the directory.
 *
 * The copy is another directory, or a tar archive on standard output.
 */
class ExportFilesCommand extends FilesCommand {

  /**
   * Replaces the files in the source itself.
   */
  protected VariableFlag $inPlaceOption;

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

    $this->inPlaceOption = new VariableFlag('in-place', 'SANITIZER_FILES_IN_PLACE', 'Replace the files in the source itself, and delete the ones to leave out. This cannot be undone');
    $this->getDefinition()->addOption($this->inPlaceOption);
  }

  /**
   * {@inheritdoc}
   */
  protected function executeMap(FilesMap $map, FileWalker $walker, InputInterface $input, OutputInterface $output): void {
    $directory = $input->getArgument('directory');
    $cache = new DummyCache($this->resolveNotEmpty($this->cacheDirOption, $input) ?? DummyCache::getDefaultPath(), (string) $this->getApplication()?->getVersion());
    $exporter = new FilesExporter(dummyCache: $cache);
    $target = NULL;

    if ($this->inPlaceOption->resolve($input)) {
      if ($directory !== NULL) {
        throw new ConfigException('A target directory and "--in-place" cannot be used together. If the "SANITIZER_FILES_IN_PLACE" variable is set, use "--no-in-place" to write to the directory.');
      }

      $this->checkInputFiles($map, $walker->getRoot(), $input);
      $report = $exporter->exportInPlace($map, $walker);
    }
    else {
      $target = is_string($directory) ? new FilesTarget($directory) : new TarTarget();
      $report = $exporter->export($map, $walker, $target);
    }

    $warning = $cache->getWarning();

    if ($warning !== NULL) {
      $this->writeWarning($output, $warning);
    }

    if ($target instanceof TarTarget) {
      $report->addCount('Files that got shorter during the run, filled with zero bytes', $target->getFilledCount());
    }

    $this->writeReport($output, $report);
  }

  /**
   * Refuse a source that has a file the run itself needs.
   *
   * The run would replace the file, and could not be repeated after it stops.
   */
  protected function checkInputFiles(FilesMap $map, string $source, InputInterface $input): void {
    $files = [$this->configOption->resolve($input) ?? static::DEFAULT_CONFIG];

    foreach ($map->getRules() as $rule) {
      $files[] = $rule->decision->file;
    }

    foreach (array_unique(array_filter($files, is_string(...))) as $file) {
      $path = realpath($file);

      if ($path === FALSE) {
        throw new ConfigException(sprintf('The file "%s" cannot be found on the disk. With "--in-place", use a path and not a URL.', $file));
      }

      if (DirectoryPath::isInside(dirname($path), $source)) {
        throw new ConfigException(sprintf('The file "%s" is inside the source. With "--in-place", keep the configuration file and the replacement files outside it.', $file));
      }
    }
  }

}
