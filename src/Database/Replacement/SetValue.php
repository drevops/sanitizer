<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Replacement;

/**
 * Writes the same text or number in every row.
 */
class SetValue implements ReplacementInterface {

  public function __construct(protected string|int|float $value) {}

  /**
   * {@inheritdoc}
   */
  public function replace(string|int|float|bool $value, array $row): string|int|float {
    return $this->value;
  }

}
