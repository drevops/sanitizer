<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Dump;

/**
 * Changes the values of the rows of 1 table before they are written.
 */
class RowTransformer {

  /**
   * Create a transformer.
   *
   * @param array<int, \DrevOps\Sanitizer\Database\Rule\ColumnReplacer> $replacers
   *   The replacers, keyed by the index of the column in a row.
   */
  public function __construct(protected array $replacers) {}

  /**
   * Transform a row.
   *
   * @param list<string|null> $row
   *   The real values, in the order of the columns of the table. A value of a
   *   binary column is its bytes.
   *
   * @return list<string|null>
   *   The values to write, in the same order.
   */
  public function transform(array $row): array {
    $result = $row;

    foreach ($this->replacers as $index => $replacer) {
      $value = $row[$index];

      if ($value !== NULL) {
        // A replacer always gets the real row, in any order of the columns.
        $result[$index] = $replacer->replace($value, $row);
      }
    }

    /** @var list<string|null> $result */
    return $result;
  }

}
