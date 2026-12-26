<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Files;

/**
 * Compares directories, including ones that do not exist yet.
 */
final class DirectoryPath {

  /**
   * Get the absolute path to a directory, with links resolved.
   *
   * The parts that do not exist are added to the path as they are.
   */
  public static function resolve(string $path): string {
    $resolved = str_starts_with($path, '/') ? '/' : (string) getcwd();

    foreach (explode('/', $path) as $name) {
      if (in_array($name, ['', '.'], TRUE)) {
        continue;
      }

      $next = $name === '..' ? dirname($resolved) : rtrim($resolved, '/') . '/' . $name;
      $existing = realpath($next);
      $resolved = $existing === FALSE ? $next : $existing;
    }

    return $resolved;
  }

  /**
   * Tell whether a directory is another directory or is anywhere below it.
   *
   * Compares the directories themselves. The same directory can have 2 paths,
   * for example on a file system that ignores case.
   *
   * @param string $directory
   *   Absolute path, with links resolved. The directory does not have to exist.
   * @param string $parent
   *   Path to a directory that exists.
   */
  public static function isInside(string $directory, string $parent): bool {
    $parent_status = @stat($parent);

    do {
      $status = @stat($directory);

      if ($parent_status !== FALSE && $status !== FALSE && $status['ino'] === $parent_status['ino'] && $status['dev'] === $parent_status['dev']) {
        return TRUE;
      }

      $child = $directory;
      $directory = dirname($directory);
    } while ($directory !== $child);

    return FALSE;
  }

}
