<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Files;

use DrevOps\Sanitizer\Report\Report;

/**
 * Yields the files of a directory 1 at a time.
 *
 * Never holds a list of files, so memory use doesn't grow with their number.
 */
class FileWalker {

  use FileCallTrait;

  /**
   * The most bytes of stored names to hold in memory.
   */
  protected const int NAMES_MEMORY = 4 * 1024 * 1024;

  /**
   * The number of links that the last walk left out.
   */
  protected int $linksCount = 0;

  /**
   * The number of sockets, pipes and devices that the last walk left out.
   */
  protected int $specialsCount = 0;

  /**
   * Construct a walker.
   *
   * @param string $source
   *   Path to the directory. It can be a link itself.
   */
  public function __construct(protected string $source) {}

  /**
   * Get the absolute path to the directory, with links resolved.
   *
   * @throws \DrevOps\Sanitizer\Files\FilesException
   *   When the source is not a directory.
   */
  public function getRoot(): string {
    $root = is_dir($this->source) ? realpath($this->source) : FALSE;

    return $root === FALSE ? throw new FilesException(sprintf('The source "%s" is not a directory or cannot be read.', $this->source)) : $root;
  }

  /**
   * Walk the directory and everything below it.
   *
   * Links are not followed. The counts are complete after the last file.
   *
   * @return \Generator<int, string>
   *   The paths of the files, relative to the source, in no fixed order. The
   *   keys repeat.
   *
   * @throws \DrevOps\Sanitizer\Files\FilesException
   *   When a directory can't be read.
   */
  public function walk(): \Generator {
    yield from $this->start(FALSE);
  }

  /**
   * Walk the directory while the caller replaces and deletes its files.
   *
   * Reads all the names of a directory before it yields the first file. A
   * directory that changes while it is read can skip a name or repeat it. A
   * name that is gone or has another type when its turn comes is an error.
   *
   * @return \Generator<int, string>
   *   The same paths as from walk().
   *
   * @throws \DrevOps\Sanitizer\Files\FilesException
   *   When a directory or the type of a file can't be read.
   */
  public function walkForChanges(): \Generator {
    yield from $this->start(TRUE);
  }

  /**
   * Get the number of links that the last walk left out.
   */
  public function getLinksCount(): int {
    return $this->linksCount;
  }

  /**
   * Get the number of sockets, pipes and devices that the last walk left out.
   */
  public function getSpecialsCount(): int {
    return $this->specialsCount;
  }

  /**
   * Start a walk.
   *
   * @param bool $is_changing
   *   Whether the caller changes the files.
   *
   * @return \Generator<int, string>
   *   The paths of the files.
   */
  protected function start(bool $is_changing): \Generator {
    $this->linksCount = 0;
    $this->specialsCount = 0;

    // Refuses a wrong source.
    $this->getRoot();

    yield from $this->walkDirectory('', $is_changing);
  }

  /**
   * Walk 1 directory.
   *
   * @param string $prefix
   *   The path of the directory, relative to the source. Empty for the source,
   *   and with "/" at the end for every other directory.
   * @param bool $is_changing
   *   Whether the caller changes the files.
   *
   * @return \Generator<int, string>
   *   The paths of the files.
   */
  protected function walkDirectory(string $prefix, bool $is_changing): \Generator {
    $directory = $this->source . '/' . $prefix;
    // Without the permission to search the directory, its names can be read but
    // the types of its files can't.
    $handle = is_executable($directory) ? @opendir($directory) : FALSE;

    if ($handle === FALSE) {
      throw new FilesException(sprintf('The directory "%s" cannot be read.', Report::escapeControls(rtrim($directory, '/'))));
    }

    try {
      $names = $this->readNames($handle);

      foreach ($is_changing ? $this->storeNames($names, $directory) : $names as $listed_type => $name) {
        $path = $prefix . $name;

        if ($is_changing) {
          // PHP remembers the type of the last file.
          clearstatcache();
        }

        // A file that was deleted after its name was read has no type.
        $type = @filetype($directory . $name);

        if ($is_changing && $type !== $listed_type) {
          // The real content can still be there under another name, or its path
          // can be too long.
          throw new FilesException(sprintf('"%s" was moved, deleted or replaced during the run, or its path is too long.', Report::escapeControls($directory . $name)));
        }

        if ($type === 'dir') {
          yield from $this->walkDirectory($path . '/', $is_changing);
        }
        elseif ($type === 'file') {
          yield $path;
        }
        elseif ($type === 'link') {
          $this->linksCount++;
        }
        elseif ($type !== FALSE) {
          $this->specialsCount++;
        }
      }
    }
    finally {
      closedir($handle);
    }
  }

  /**
   * Read the names in a directory.
   *
   * @param resource $handle
   *   The open directory.
   *
   * @return \Generator<int, string>
   *   The names.
   */
  protected function readNames(mixed $handle): \Generator {
    while (($name = readdir($handle)) !== FALSE) {
      if (!in_array($name, ['.', '..'], TRUE)) {
        yield $name;
      }
    }
  }

  /**
   * Read all names and their types before the first one is used.
   *
   * PHP moves them to a temporary file when they take too much memory.
   *
   * @param iterable<string> $names
   *   The names.
   * @param string $directory
   *   The path of their directory, with "/" at the end.
   *
   * @return \Generator<string, string>
   *   The same names, keyed by type. The type is empty if it can't be read. The
   *   keys repeat.
   *
   * @throws \DrevOps\Sanitizer\Files\FilesException
   *   When the names can't be stored, or not all of them can be read again.
   */
  protected function storeNames(iterable $names, string $directory): \Generator {
    $error = 'Cannot store the names of the files';
    $store = $this->call($error, static fn(): mixed => fopen('php://temp/maxmemory:' . static::NAMES_MEMORY, 'w+b'));
    $count = 0;

    try {
      foreach ($names as $name) {
        // A name can have any character except "/" and the null byte.
        $record = @filetype($directory . $name) . '/' . $name . "\0";
        $this->call($error, static fn(): bool => fwrite($store, $record) === strlen($record));
        $count++;
      }

      $this->call($error, static fn(): bool => rewind($store));

      while (($record = stream_get_line($store, 0, "\0")) !== FALSE) {
        $count--;
        $length = (int) strpos($record, '/');
        yield substr($record, 0, $length) => substr($record, $length + 1);
      }

      // A failed read looks like the end of the names.
      if ($count !== 0) {
        throw new FilesException($error . '.');
      }
    }
    finally {
      fclose($store);
    }
  }

}
