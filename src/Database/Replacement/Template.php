<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Replacement;

/**
 * Writes a text that can have values of other columns of the row in it.
 */
class Template implements ReplacementInterface {

  /**
   * Create a template.
   *
   * @param list<string|int> $parts
   *   The parts of the text in their order. A string is written as it is, and a
   *   number is the index of a column.
   */
  public function __construct(protected array $parts) {}

  /**
   * Split a text into its parts.
   *
   * @param string $text
   *   The text, where "{name}" stands for a column, and "{{" and "}}" stand for
   *   a brace.
   *
   * @return list<array{string, bool}>|null
   *   The parts in their order. The second value of a part is TRUE when the
   *   first one is the name of a column. NULL when a brace has no pair.
   */
  public static function parse(string $text): ?array {
    if (preg_match_all('/\G(?:(?<text>(?:[^{}]|\{\{|\}\})+)|\{(?<column>[^{}]+)\})/', $text, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL) === FALSE) {
      return NULL;
    }

    if (implode('', array_column($matches, 0)) !== $text) {
      return NULL;
    }

    $parts = [];

    foreach ($matches as $match) {
      $text = str_replace(['{{', '}}'], ['{', '}'], (string) $match['text']);
      $parts[] = isset($match['column']) ? [$match['column'], TRUE] : [$text, FALSE];
    }

    return $parts;
  }

  /**
   * {@inheritdoc}
   */
  public function replace(string|int|float|bool $value, array $row): string {
    $text = '';

    foreach ($this->parts as $part) {
      $text .= is_int($part) ? $row[$part] : $part;
    }

    return $text;
  }

}
