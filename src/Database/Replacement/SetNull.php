<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Replacement;

/**
 * Removes the value.
 */
class SetNull implements ReplacementInterface {

  /**
   * {@inheritdoc}
   */
  public function replace(string|int|float|bool $value, array $row): null {
    return NULL;
  }

}
