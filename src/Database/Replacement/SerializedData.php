<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Replacement;

/**
 * Replaces values inside serialized PHP, without creating its objects.
 */
class SerializedData extends StructuredData {

  /**
   * {@inheritdoc}
   */
  protected function decode(string $value): mixed {
    return unserialize($value, ['allowed_classes' => FALSE]);
  }

  /**
   * {@inheritdoc}
   */
  protected function encode(array|\stdClass $data): string {
    return serialize($data);
  }

  /**
   * {@inheritdoc}
   */
  protected function getEmpty(): string {
    return 'a:0:{}';
  }

}
