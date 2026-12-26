<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Files;

/**
 * Finds a path that leads to an open file, and to no other one.
 *
 * PHP changes the permissions and the owner of a file only by its path, and
 * another process can put a link in its place.
 */
trait OpenFileTrait {

  /**
   * The directory where Linux has a link for each open file of the process.
   */
  protected const string DESCRIPTORS_DIR = '/proc/self/fd';

  /**
   * Get the path of the open file itself, which only Linux has.
   *
   * @param resource $handle
   *   The open file.
   *
   * @return string|null
   *   The path, or NULL when the system has none.
   */
  protected function getDescriptorPath(mixed $handle): ?string {
    foreach (is_dir(static::DESCRIPTORS_DIR) ? scandir(static::DESCRIPTORS_DIR) ?: [] : [] as $name) {
      $descriptor = static::DESCRIPTORS_DIR . '/' . $name;

      if ($this->isOpenFile($handle, @stat($descriptor))) {
        return $descriptor;
      }
    }

    return NULL;
  }

  /**
   * Set the permissions of an open file.
   *
   * Some file systems have no permissions and refuse this. Without a path of
   * the open file itself, a link that is there for a moment can go unnoticed.
   *
   * @param resource $handle
   *   The open file.
   * @param string $path
   *   The path that the file was opened with.
   * @param int $permissions
   *   The permissions.
   */
  protected function setOpenFilePermissions(mixed $handle, string $path, int $permissions): void {
    $descriptor = $this->getDescriptorPath($handle);

    if ($descriptor === NULL && !is_dir(static::DESCRIPTORS_DIR) && $this->isOpenFile($handle, @lstat($path))) {
      $descriptor = $path;
    }

    if ($descriptor !== NULL) {
      @chmod($descriptor, $permissions);
    }
  }

  /**
   * Tell whether a status is the one of an open file.
   *
   * @param resource $handle
   *   The open file.
   * @param array<array-key, int>|false $status
   *   The result of stat() or lstat().
   */
  protected function isOpenFile(mixed $handle, array|false $status): bool {
    $opened = fstat($handle);

    return $opened !== FALSE && $status !== FALSE && $opened['ino'] === $status['ino'] && $opened['dev'] === $status['dev'];
  }

}
