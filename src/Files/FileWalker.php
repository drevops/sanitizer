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
    $this->linksCount = 0;
    $this->specialsCount = 0;

    // Refuses a wrong source.
    $this->getRoot();

    yield from $this->walkDirectory('');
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
   * Walk 1 directory.
   *
   * @param string $prefix
   *   The path of the directory, relative to the source. Empty for the source,
   *   and with "/" at the end for every other directory.
   *
   * @return \Generator<int, string>
   *   The paths of the files.
   */
  protected function walkDirectory(string $prefix): \Generator {
    $directory = $this->source . '/' . $prefix;
    // Without the permission to search the directory, its names can be read but
    // the types of its files can't.
    $handle = is_executable($directory) ? @opendir($directory) : FALSE;

    if ($handle === FALSE) {
      throw new FilesException(sprintf('The directory "%s" cannot be read.', Report::escapeControls(rtrim($directory, '/'))));
    }

    try {
      while (($name = readdir($handle)) !== FALSE) {
        if (in_array($name, ['.', '..'], TRUE)) {
          continue;
        }

        $path = $prefix . $name;
        // A file that was deleted after its name was read has no type.
        $type = @filetype($directory . $name);

        if ($type === 'dir') {
          yield from $this->walkDirectory($path . '/');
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

}
