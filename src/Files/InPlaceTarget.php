<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Files;

use DrevOps\Sanitizer\Report\Report;

/**
 * Replaces and deletes files in the source itself.
 *
 * The new content goes to a temporary file in the same directory, which is then
 * renamed. So a file always has its complete old or its complete new content.
 *
 * Another process can replace a directory with a link at any time. Every change
 * is made from inside the directory with relative names, so it can't end up in
 * another one.
 */
class InPlaceTarget {

  use FileCallTrait;

  /**
   * Matches the name of a temporary file.
   */
  protected const string TEMPORARY_PATTERN = '/^\.sanitizer-[0-9a-f]{16}\.tmp$/D';

  /**
   * The directory where Linux has a link for each open file of the process.
   */
  protected const string DESCRIPTORS_DIR = '/proc/self/fd';

  /**
   * Get the path to a directory as the system writes it.
   *
   * On a file system that ignores case, realpath() keeps the case that was
   * typed.
   */
  public function resolve(string $directory): string {
    return $this->callIn($directory, NULL, static fn(): string => (string) getcwd());
  }

  /**
   * Tell whether a file is the temporary file of a run that was stopped.
   */
  public function isTemporary(string $path): bool {
    return preg_match(static::TEMPORARY_PATTERN, $this->getName($path)) === 1;
  }

  /**
   * Replace the content of a file, and keep its permissions.
   *
   * @param string $path
   *   The path of the file, starting with a path from resolve().
   * @param iterable<string> $chunks
   *   The new content.
   *
   * @throws \DrevOps\Sanitizer\Files\FilesException
   *   When the file can't be replaced. It still has its old content.
   */
  public function replace(string $path, iterable $chunks): void {
    $directory = dirname($path);

    $this->callIn($directory, $directory, function () use ($path, $chunks): void {
      $error = sprintf('Cannot replace "%s"', $path);
      // The "./" stops PHP from reading a name such as "data:a" as a URL.
      $name = './' . $this->getName($path);
      $status = $this->call($error, static fn(): array|false => lstat($name));
      $temporary = './.sanitizer-' . bin2hex(random_bytes(8)) . '.tmp';
      $umask = umask(0177);

      try {
        $handle = $this->call($error, static fn(): mixed => fopen($temporary, 'xb'));
      }
      finally {
        umask($umask);
      }

      try {
        try {
          foreach ($chunks as $chunk) {
            $this->call($error, static fn(): bool => fwrite($handle, $chunk) === strlen($chunk));
          }

          $this->copyAccess($handle, $temporary, $status);
        }
        finally {
          fclose($handle);
        }

        $this->call($error, static fn(): bool => rename($temporary, $name));
      }
      catch (\Throwable $exception) {
        @unlink($temporary);

        throw $exception;
      }
    });
  }

  /**
   * Delete a file.
   *
   * @param string $path
   *   The path of the file, starting with a path from resolve().
   *
   * @throws \DrevOps\Sanitizer\Files\FilesException
   *   When the file can't be deleted.
   */
  public function delete(string $path): void {
    $directory = dirname($path);

    $this->callIn($directory, $directory, function () use ($path): void {
      $this->call(sprintf('Cannot delete "%s"', $path), fn(): bool => unlink('./' . $this->getName($path)));
    });
  }

  /**
   * Give the temporary file the owner, group and permissions of the original.
   *
   * Another process can put a link in place of the temporary file, and these
   * functions follow links. On Linux, they get the open file itself. Other
   * systems have only its path, so the owner and the group aren't copied there.
   *
   * @param resource $handle
   *   The open temporary file.
   * @param string $temporary
   *   The path of the temporary file.
   * @param array<array-key, int> $status
   *   The status of the original.
   */
  protected function copyAccess(mixed $handle, string $temporary, array $status): void {
    $opened = fstat($handle);
    $is_open_file = static fn(array|false $other): bool => $opened !== FALSE && $other !== FALSE && $opened['ino'] === $other['ino'] && $opened['dev'] === $other['dev'];
    $permissions = $status['mode'] & 0777;

    if (!is_dir(static::DESCRIPTORS_DIR)) {
      if ($is_open_file(@lstat($temporary))) {
        @chmod($temporary, $permissions);
      }

      return;
    }

    foreach (scandir(static::DESCRIPTORS_DIR) ?: [] as $name) {
      $descriptor = static::DESCRIPTORS_DIR . '/' . $name;

      if ($is_open_file(@stat($descriptor))) {
        // Only the root user can change the owner, and some file systems have
        // neither owners nor permissions.
        @chown($descriptor, $status['uid']);
        @chgrp($descriptor, $status['gid']);
        @chmod($descriptor, $permissions);

        return;
      }
    }
  }

  /**
   * Call a function with a directory as the current one.
   *
   * @param string $directory
   *   Absolute path to the directory.
   * @param string|null $expected
   *   The path that the system has to return for the directory. NULL for any.
   * @param \Closure(): T $call
   *   The function.
   *
   * @return T
   *   The result of the function.
   *
   * @throws \DrevOps\Sanitizer\Files\FilesException
   *   When the path leads to another directory, for example through a link.
   *
   * @template T
   */
  protected function callIn(string $directory, ?string $expected, \Closure $call): mixed {
    $previous = getcwd();
    $this->call(sprintf('Cannot open the directory "%s"', $directory), static fn(): bool => chdir($directory));

    try {
      $current = $this->call(sprintf('Cannot find the path of the directory "%s"', $directory), static fn(): string|false => getcwd());

      if ($expected !== NULL && $current !== $expected) {
        throw new FilesException(sprintf('The directory "%s" was moved or replaced during the run.', Report::escapeControls($directory)));
      }

      // PHP remembers the status of a relative path from another directory.
      clearstatcache(TRUE);

      return $call();
    }
    finally {
      if ($previous !== FALSE) {
        chdir($previous);
      }

      clearstatcache(TRUE);
    }
  }

  /**
   * Get the last part of a path.
   *
   * The result of basename() depends on the locale.
   */
  protected function getName(string $path): string {
    return substr($path, (int) strrpos($path, '/') + 1);
  }

}
