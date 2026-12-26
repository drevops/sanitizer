<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Rule;

use DrevOps\Sanitizer\Database\Replacement\ReplacementInterface;

/**
 * A replacement and the rows that it is for.
 */
readonly class ReplacementCase {

  /**
   * Create a case.
   *
   * @param \DrevOps\Sanitizer\Database\Replacement\ReplacementInterface $replacement
   *   The replacement.
   * @param list<\DrevOps\Sanitizer\Database\Rule\Condition> $conditions
   *   The conditions, which all have to match the row.
   * @param bool $isChecked
   *   Whether a result can be a value that doesn't fit the column.
   */
  public function __construct(
    public ReplacementInterface $replacement,
    public array $conditions = [],
    public bool $isChecked = FALSE,
  ) {}

  /**
   * Check if the case is for a row.
   *
   * @param list<string|null> $row
   *   The real values.
   */
  public function matches(array $row): bool {
    foreach ($this->conditions as $condition) {
      if (!$condition->matches($row)) {
        return FALSE;
      }
    }

    return TRUE;
  }

}
