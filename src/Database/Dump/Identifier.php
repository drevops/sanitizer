<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Dump;

/**
 * Quotes the names of tables and columns.
 */
class Identifier {

  /**
   * Quote a name.
   */
  public static function quote(string $name): string {
    return '`' . str_replace('`', '``', $name) . '`';
  }

  /**
   * Quote names and join them with commas.
   *
   * @param array<string> $names
   *   The names.
   */
  public static function quoteList(array $names): string {
    return implode(', ', array_map(static::quote(...), $names));
  }

}
