<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Replacement;

/**
 * Writes a random name at a domain that is reserved for examples.
 */
class RandomizeEmail extends RandomizeText {

  /**
   * The ends of the addresses. All of them have the same length.
   */
  protected const array DOMAINS = ['@example.com', '@example.net', '@example.org'];

  /**
   * The number of characters that a column needs for the shortest address.
   */
  public const int MIN_COLUMN_LENGTH = 13;

  /**
   * {@inheritdoc}
   */
  public function replace(string|int|float|bool $value, array $row): string {
    if ($value === '') {
      return '';
    }

    $domain = static::DOMAINS[$this->randomizer->getInt(0, count(static::DOMAINS) - 1)];
    $name = is_string($value) ? explode('@', $value, 2)[0] : '';

    return $this->createText($name, $this->maxLength - strlen($domain)) . $domain;
  }

}
