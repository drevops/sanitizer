<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Replacement;

/**
 * Keeps the real value.
 */
class Keep implements ReplacementInterface {

  /**
   * {@inheritdoc}
   */
  public function replace(string|int|float|bool $value, array $row): string|int|float|bool {
    return $value;
  }

}
