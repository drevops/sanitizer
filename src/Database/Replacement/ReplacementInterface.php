<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Replacement;

/**
 * Gives the value that a dump has in place of a real one.
 */
interface ReplacementInterface {

  /**
   * Replace a value.
   *
   * @param string|int|float|bool $value
   *   The real value. A value of a column is always a string, and the value of
   *   a binary column is its bytes. The other types come from inside JSON and
   *   serialized PHP. NULL is never replaced.
   * @param list<string|null> $row
   *   The real values of the row, in the order of the columns of the table.
   *
   * @return string|int|float|bool|null
   *   The value to write.
   */
  public function replace(string|int|float|bool $value, array $row): string|int|float|bool|null;

}
