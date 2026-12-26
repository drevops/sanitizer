<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Replacement;

use DrevOps\Sanitizer\Database\Number;

/**
 * Replaces values inside JSON.
 *
 * PHP has no exact type for some numbers of JSON. While the value is changed,
 * each of them is a text that starts with a random mark.
 */
class JsonData extends StructuredData {

  /**
   * Matches a number.
   */
  protected const string NUMBER = '/-?\d+(?:\.\d+)?(?:e[+-]?\d+)?/i';

  /**
   * The start of a text that is a number.
   */
  protected string $mark;

  /**
   * {@inheritdoc}
   */
  public function __construct(array $replacements, int $max_length = PHP_INT_MAX) {
    parent::__construct($replacements, $max_length);

    // The data can't have a mark that it doesn't know.
    $this->mark = bin2hex(random_bytes(16)) . ':';
  }

  /**
   * {@inheritdoc}
   */
  protected function decode(string $value): mixed {
    // Most values have no number that PHP could change.
    if (preg_match('/\d{16}|\d[.e][\d+-]|-0/i', $value) === 1) {
      $value = $this->markNumbers($value);
    }

    // Objects keep the difference between an empty map and an empty list.
    return json_decode($value, FALSE, self::MAX_DEPTH, JSON_THROW_ON_ERROR);
  }

  /**
   * {@inheritdoc}
   */
  protected function encode(array|\stdClass $data): string {
    $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_LINE_TERMINATORS | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    return preg_replace('/"' . $this->mark . '([^"]+)"/', '$1', $json) ?? throw new UnreadableDataException();
  }

  /**
   * {@inheritdoc}
   */
  protected function getEmpty(): string {
    return '{}';
  }

  /**
   * {@inheritdoc}
   */
  protected function getValue(string|int|float|bool $item): string|int|float|bool {
    return is_string($item) && str_starts_with($item, $this->mark) ? substr($item, strlen($this->mark)) : $item;
  }

  /**
   * Turn the numbers that PHP would change into marked texts.
   */
  protected function markNumbers(string $value): string {
    // A mark would turn some damaged numbers into valid JSON.
    if (!json_validate($value, self::MAX_DEPTH)) {
      throw new UnreadableDataException();
    }

    $marked = '';
    $offset = 0;
    $length = strlen($value);

    // An expression that matches the texts too fails on a very long one.
    while ($offset < $length) {
      $start = $offset + strcspn($value, '"', $offset);
      $end = $this->findTextEnd($value, $start + 1);
      $marked .= preg_replace_callback(static::NUMBER, fn(array $matches): string => $this->isExact($matches[0]) ? $matches[0] : '"' . $this->mark . $matches[0] . '"', substr($value, $offset, $start - $offset));
      $marked .= substr($value, $start, $end - $start);
      $offset = $end;
    }

    return $marked;
  }

  /**
   * Find the position after the quote that ends a text.
   */
  protected function findTextEnd(string $value, int $offset): int {
    $length = strlen($value);

    while ($offset < $length) {
      $offset += strcspn($value, '"\\', $offset);

      if (substr($value, $offset, 1) !== '\\') {
        return $offset + 1;
      }

      $offset += 2;
    }

    return $length;
  }

  /**
   * Check if PHP can read a number and write the same one.
   */
  protected function isExact(string $number): bool {
    if (preg_match('/[.e]/i', $number) !== 1) {
      return (string) (int) $number === $number;
    }

    return Number::normalize(Number::format((float) $number)) === Number::normalize($number);
  }

}
