<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Rule;

use DrevOps\Sanitizer\Database\Dump\Column;
use DrevOps\Sanitizer\Database\Dump\ColumnType;
use DrevOps\Sanitizer\Database\Number;

/**
 * Checks if a column of a row has 1 of the expected values.
 *
 * Numbers are compared as numbers, and text exactly.
 */
class Condition {

  /**
   * The expected values, as keys.
   *
   * @var array<array-key, true>
   */
  protected array $values;

  /**
   * Whether NULL is an expected value.
   */
  protected bool $isNullExpected;

  /**
   * Whether equal numbers of the column can have different forms.
   */
  protected bool $isNormalized;

  /**
   * Create a condition.
   *
   * @param \DrevOps\Sanitizer\Database\Dump\Column $column
   *   The column.
   * @param int $index
   *   The index of the column in a row.
   * @param list<string|null> $values
   *   The expected values. For a number column, each one is a number.
   */
  public function __construct(Column $column, protected int $index, array $values) {
    $is_number = $column->type === ColumnType::Number;
    $texts = array_filter($values, is_string(...));

    $this->values = array_fill_keys($is_number ? array_map(Number::normalize(...), $texts) : $texts, TRUE);
    $this->isNullExpected = in_array(NULL, $values, TRUE);
    // The server writes integers in 1 form, and this runs for every row.
    $this->isNormalized = $is_number && (in_array($column->dataType, ['decimal', 'double', 'float'], TRUE) || str_contains($column->definition, 'zerofill'));
  }

  /**
   * Check a row.
   *
   * @param list<string|null> $row
   *   The real values.
   */
  public function matches(array $row): bool {
    $value = $row[$this->index];

    if ($value === NULL) {
      return $this->isNullExpected;
    }

    return isset($this->values[$this->isNormalized ? Number::normalize($value) : $value]);
  }

}
