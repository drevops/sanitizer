<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Dump;

/**
 * Changes the values of a row before they are written.
 */
class RowTransformer {

  /**
   * Transform a row.
   *
   * @param \DrevOps\Sanitizer\Database\Dump\Table $table
   *   The table of the row.
   * @param list<string|null> $row
   *   The real values, in the order of the columns of the table. A value of a
   *   binary column is its bytes.
   *
   * @return list<string|null>
   *   The values to write, in the same order.
   */
  public function transform(Table $table, array $row): array {
    return $row;
  }

}
