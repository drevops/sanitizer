<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Files;

use DrevOps\Sanitizer\Report\Report;

/**
 * Turns the warnings of PHP's file functions into exceptions.
 */
trait FileCallTrait {

  /**
   * Call a file function, and refuse a result with a warning.
   *
   * A failed read in the middle of a file gives only a warning, and then looks
   * like the end of the file.
   *
   * @param string $error
   *   What failed, for the error message.
   * @param \Closure(): (T|false) $call
   *   Calls the function.
   *
   * @return T
   *   The result of the function.
   *
   * @throws \DrevOps\Sanitizer\Files\FilesException
   *   When the function gives a warning or returns FALSE.
   *
   * @template T
   */
  protected function call(string $error, \Closure $call): mixed {
    $warning = NULL;
    set_error_handler(static function (int $severity, string $message) use (&$warning): bool {
      $warning ??= $message;

      return TRUE;
    });

    try {
      $result = $call();
    }
    finally {
      restore_error_handler();
    }

    if ($result === FALSE || $warning !== NULL) {
      // A warning starts with the name of the function, and can have the path.
      $reason = $warning === NULL ? '' : ': ' . preg_replace('/^.*: /s', '', $warning);

      throw new FilesException(Report::escapeControls($error . $reason . '.'));
    }

    return $result;
  }

}
