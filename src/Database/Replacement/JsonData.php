<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Replacement;

/**
 * Replaces values inside JSON.
 */
class JsonData extends StructuredData {

  /**
   * {@inheritdoc}
   */
  protected function decode(string $value): mixed {
    // Objects keep the difference between an empty map and an empty list, and
    // PHP would round a number that is too large for it.
    return json_decode($value, FALSE, static::MAX_DEPTH, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
  }

  /**
   * {@inheritdoc}
   */
  protected function encode(array|\stdClass $data): string {
    return json_encode($data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_LINE_TERMINATORS | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  }

  /**
   * {@inheritdoc}
   */
  protected function getEmpty(): string {
    return '{}';
  }

}
