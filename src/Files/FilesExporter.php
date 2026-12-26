<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Files;

use DrevOps\Sanitizer\Dummy\DummyGenerator;
use DrevOps\Sanitizer\Dummy\DummyText;
use DrevOps\Sanitizer\Report\Report;

/**
 * Writes a sanitized copy of a files directory, 1 file at a time.
 */
class FilesExporter {

  use FileCallTrait;

  /**
   * The most bytes of a file to hold in memory.
   */
  protected const int CHUNK_SIZE = 1024 * 1024;

  /**
   * How many times to open a file that is replaced at the same moment.
   */
  protected const int OPEN_ATTEMPTS = 3;

  public function __construct(protected DummyGenerator $dummyGenerator = new DummyGenerator()) {}

  /**
   * Write a copy.
   *
   * @param \DrevOps\Sanitizer\Files\FilesMap $map
   *   Decides what happens to each file.
   * @param \DrevOps\Sanitizer\Files\FileWalker $walker
   *   Gives the files of the source.
   * @param \DrevOps\Sanitizer\Files\FilesTarget $target
   *   The directory to write to. Only a complete copy stays there.
   *
   * @return \DrevOps\Sanitizer\Report\Report
   *   The numbers of files and links.
   *
   * @throws \DrevOps\Sanitizer\Config\ConfigException
   *   When the target can't be used. Nothing is written.
   * @throws \DrevOps\Sanitizer\Files\FilesException
   *   When a file can't be read or written.
   */
  public function export(FilesMap $map, FileWalker $walker, FilesTarget $target): Report {
    $root = $walker->getRoot();
    $counts = ['Files kept' => 0, 'Files replaced' => 0, 'Files left out' => 0];

    try {
      $target->open($root);

      foreach ($walker->walk() as $path) {
        $decision = $map->decide($path);

        if ($decision->action === Action::Exclude) {
          $counts['Files left out']++;
        }
        elseif ($this->exportFile($root . '/' . $path, $path, $decision, $target)) {
          $counts[$decision->action === Action::Keep ? 'Files kept' : 'Files replaced']++;
        }
      }

      $target->commit();
    }
    finally {
      $target->close();
    }

    $report = new Report();

    foreach ($counts as $label => $count) {
      $report->addCount($label, $count);
    }

    return $report->addCount('Links skipped', $walker->getLinksCount())->addCount('Sockets, pipes and devices skipped', $walker->getSpecialsCount());
  }

  /**
   * Write 1 file of the copy.
   *
   * @return bool
   *   FALSE when the original is no longer there.
   */
  protected function exportFile(string $original, string $path, Decision $decision, FilesTarget $target): bool {
    if ($decision->action === Action::Keep) {
      $handle = $this->openOriginal($original);

      if ($handle === NULL) {
        return FALSE;
      }

      $target->write($path, $this->read($handle, $original), (int) (fstat($handle)['mode'] ?? 0));

      return TRUE;
    }

    if (!$this->isOriginal($original)) {
      return FALSE;
    }

    $permissions = (int) @fileperms($original);

    if ($decision->file !== NULL) {
      $file = $decision->file;
      $handle = $this->call(sprintf('Cannot read "%s"', $file), static fn(): mixed => fopen($file, 'rb'));
      $target->write($path, $this->read($handle, $file), $permissions);
    }
    else {
      $target->write($path, [$this->dummyGenerator->generate($original, $decision->text ?? DummyText::DEFAULT)], $permissions);
    }

    return TRUE;
  }

  /**
   * Open a file of the source, and never one outside it.
   *
   * The site can replace a directory with a link after its files were listed.
   *
   * @param string $path
   *   Absolute path to the file, without links.
   *
   * @return resource|null
   *   The open file, or NULL when it is no longer there.
   */
  protected function openOriginal(string $path): mixed {
    for ($attempt = 0; $attempt < static::OPEN_ATTEMPTS; $attempt++) {
      if (!$this->isOriginal($path)) {
        return NULL;
      }

      // Without "n", opening a named pipe blocks until something writes to it.
      $handle = @fopen($path, 'rbn');

      if ($handle === FALSE) {
        continue;
      }

      $opened = fstat($handle);
      $current = $this->isOriginal($path) ? @lstat($path) : FALSE;

      if ($opened !== FALSE && $current !== FALSE && $opened['ino'] === $current['ino'] && $opened['dev'] === $current['dev']) {
        return $handle;
      }

      fclose($handle);
    }

    throw new FilesException(sprintf('The file "%s" cannot be read.', Report::escapeControls($path)));
  }

  /**
   * Tell whether a path is still a file, with no link on the way to it.
   *
   * @phpstan-impure
   */
  protected function isOriginal(string $path): bool {
    // PHP remembers resolved paths for 2 minutes.
    clearstatcache(TRUE);

    return @filetype($path) === 'file' && realpath($path) === $path;
  }

  /**
   * Read a file in chunks, and close it.
   *
   * @param resource $handle
   *   The open file.
   * @param string $path
   *   The path of the file, for the error message.
   *
   * @return \Generator<int, string>
   *   The chunks.
   */
  protected function read(mixed $handle, string $path): \Generator {
    try {
      while (!feof($handle)) {
        yield $this->call(sprintf('Cannot read "%s"', $path), static fn(): string|false => fread($handle, self::CHUNK_SIZE));
      }
    }
    finally {
      fclose($handle);
    }
  }

}
