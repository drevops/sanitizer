<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Dummy;

/**
 * Opens an original file to read its size.
 */
class OriginalFile {

  /**
   * The mode bits with the type of a file, and their value for a regular file.
   */
  protected const int TYPE_MASK = 0170000;
  protected const int TYPE_FILE = 0100000;

  /**
   * Open a regular file, and nothing else.
   *
   * @return resource|null
   *   The open file, or NULL when it can't be read.
   */
  public static function open(string $path): mixed {
    // Another process can replace the file before it is opened. Without "n",
    // opening a named pipe blocks until something writes to it.
    $handle = is_file($path) ? @fopen($path, 'rbn') : FALSE;

    if ($handle === FALSE) {
      return NULL;
    }

    $status = fstat($handle);

    if ($status === FALSE || ($status['mode'] & self::TYPE_MASK) !== self::TYPE_FILE) {
      fclose($handle);

      return NULL;
    }

    return $handle;
  }

}
