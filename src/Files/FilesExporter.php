<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Files;

use DrevOps\Sanitizer\Dummy\DummyCache;
use DrevOps\Sanitizer\Dummy\DummyGenerator;
use DrevOps\Sanitizer\Dummy\DummyText;
use DrevOps\Sanitizer\Report\Report;

/**
 * Sanitizes a files directory, 1 file at a time.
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

  /**
   * The directory where Linux has a link for each open file of the process.
   */
  protected const string DESCRIPTORS_DIR = '/proc/self/fd';

  /**
   * Construct an exporter.
   *
   * @param \DrevOps\Sanitizer\Dummy\DummyGenerator $dummyGenerator
   *   Generates the dummies.
   * @param \DrevOps\Sanitizer\Dummy\DummyCache|null $dummyCache
   *   Keeps the generated dummies. Without it, each one is generated again.
   */
  public function __construct(protected DummyGenerator $dummyGenerator = new DummyGenerator(), protected ?DummyCache $dummyCache = NULL) {}

  /**
   * Write a copy.
   *
   * @param \DrevOps\Sanitizer\Files\FilesMap $map
   *   Decides what happens to each file.
   * @param \DrevOps\Sanitizer\Files\FileWalker $walker
   *   Gives the files of the source.
   * @param \DrevOps\Sanitizer\Files\TargetInterface $target
   *   The place to write to.
   *
   * @return \DrevOps\Sanitizer\Report\Report
   *   The numbers of files and links.
   *
   * @throws \DrevOps\Sanitizer\Config\ConfigException
   *   When the target or the cache can't be used. Nothing is written.
   * @throws \DrevOps\Sanitizer\Files\FilesException
   *   When a file can't be read or written.
   */
  public function export(FilesMap $map, FileWalker $walker, TargetInterface $target): Report {
    $root = $walker->getRoot();
    $counts = new FilesCounts();

    try {
      $target->open($root);
      $directory = $target->getDirectory();
      $this->dummyCache?->open($directory === NULL ? [$root] : [$root, $directory]);

      foreach ($walker->walk() as $path) {
        $decision = $map->decide($path);

        if ($decision->action === Action::Exclude || $this->exportFile($root . '/' . $path, $path, $decision, $target)) {
          $counts->add($decision->action);
        }
      }

      $target->commit();
    }
    finally {
      $target->close();
    }

    return $counts->createReport($walker);
  }

  /**
   * Replace the files in the source itself.
   *
   * Files that are left out of a copy are deleted. A run that was stopped can
   * be repeated: a dummy for a dummy is the same, and the temporary files of
   * the stopped run are deleted.
   *
   * @param \DrevOps\Sanitizer\Files\FilesMap $map
   *   Decides what happens to each file.
   * @param \DrevOps\Sanitizer\Files\FileWalker $walker
   *   Gives the files of the source.
   * @param \DrevOps\Sanitizer\Files\InPlaceTarget $target
   *   Replaces and deletes the files.
   *
   * @return \DrevOps\Sanitizer\Report\Report
   *   The numbers of files and links.
   *
   * @throws \DrevOps\Sanitizer\Config\ConfigException
   *   When the cache can't be used. Nothing is changed.
   * @throws \DrevOps\Sanitizer\Files\FilesException
   *   When a file can't be read, replaced or deleted. The files before it stay
   *   replaced.
   */
  public function exportInPlace(FilesMap $map, FileWalker $walker, InPlaceTarget $target = new InPlaceTarget()): Report {
    $directory = $target->resolve($walker->getRoot());
    $root = rtrim($directory, '/');
    $this->dummyCache?->open([$directory]);
    $counts = new FilesCounts();

    foreach ($walker->walkForChanges() as $path) {
      $original = $root . '/' . $path;
      clearstatcache();

      // The real content can still be there under another name.
      if (@filetype($original) !== 'file') {
        throw new FilesException(sprintf('The file "%s" was moved, deleted or replaced during the run.', Report::escapeControls($original)));
      }

      if ($target->isTemporary($original)) {
        $target->delete($original);

        continue;
      }

      $decision = $map->decide($path);

      match ($decision->action) {
        Action::Keep => NULL,
        Action::Exclude => $target->delete($original),
        Action::Dummy, Action::File => $target->replace($original, $this->createContent($original, $decision)[0]),
      };

      $counts->add($decision->action);
    }

    return $counts->createReport($walker, TRUE);
  }

  /**
   * Write 1 file of the copy.
   *
   * @return bool
   *   FALSE when the original is no longer there.
   */
  protected function exportFile(string $original, string $path, Decision $decision, TargetInterface $target): bool {
    if ($decision->action === Action::Keep) {
      $handle = $this->openOriginal($original);

      if ($handle === NULL) {
        return FALSE;
      }

      $status = $this->getStatus($handle, $original);
      $target->write($path, $this->read($handle, $original), $status['mode'], $status['size']);

      return TRUE;
    }

    if (!$this->isOriginal($original)) {
      return FALSE;
    }

    $permissions = (int) @fileperms($original);
    [$chunks, $size] = $this->createContent($original, $decision);
    $target->write($path, $chunks, $permissions, $size);

    return TRUE;
  }

  /**
   * Create the content that replaces the content of a file.
   *
   * @param string $original
   *   Absolute path to the file.
   * @param \DrevOps\Sanitizer\Files\Decision $decision
   *   The decision to use a dummy or a file of the project.
   *
   * @return array{iterable<string>, int}
   *   The chunks of the content, and its size in bytes.
   */
  protected function createContent(string $original, Decision $decision): array {
    if ($decision->file === NULL) {
      $dummy = $this->dummyGenerator->generate($original, $decision->text ?? DummyText::DEFAULT, $this->dummyCache);

      return [[$dummy], strlen($dummy)];
    }

    $file = $decision->file;
    $handle = $this->call(sprintf('Cannot read "%s"', $file), static fn(): mixed => fopen($file, 'rb'));

    return [$this->read($handle, $file), $this->getStatus($handle, $file)['size']];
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

      if ($this->isOriginal($path) && $this->isOpenedFrom($handle, $path)) {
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
   * Tell whether an open file was opened from a path, and not through a link.
   *
   * On Linux, the kernel names the path of the open file. Other systems have
   * only the path to compare with, and a link that is there for a moment can
   * go unnoticed.
   *
   * @param resource $handle
   *   The open file.
   * @param string $path
   *   Absolute path to the file, without links.
   */
  protected function isOpenedFrom(mixed $handle, string $path): bool {
    $is_open_file = static function (array|false $status) use ($handle): bool {
      $opened = fstat($handle);

      return $opened !== FALSE && $status !== FALSE && $opened['ino'] === $status['ino'] && $opened['dev'] === $status['dev'];
    };

    if (!is_dir(static::DESCRIPTORS_DIR)) {
      return $is_open_file(@lstat($path));
    }

    $is_found = FALSE;

    foreach (scandir(static::DESCRIPTORS_DIR) ?: [] as $name) {
      $descriptor = static::DESCRIPTORS_DIR . '/' . $name;

      if ($is_open_file(@stat($descriptor))) {
        if (@readlink($descriptor) !== $path) {
          return FALSE;
        }

        $is_found = TRUE;
      }
    }

    return $is_found;
  }

  /**
   * Get the permissions and the size of an open file.
   *
   * @param resource $handle
   *   The open file.
   * @param string $path
   *   The path of the file, for the error message.
   *
   * @return array{mode: int, size: int, ...}
   *   The status of the file.
   */
  protected function getStatus(mixed $handle, string $path): array {
    return $this->call(sprintf('Cannot read "%s"', $path), static fn(): array|false => fstat($handle));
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
