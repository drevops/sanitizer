<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Dummy;

/**
 * The plain text of a dummy file.
 */
class DummyText implements \Stringable {

  /**
   * The default text. Office and OpenDocument templates contain it too.
   */
  public const string DEFAULT = 'This is a dummy file.';

  /**
   * The text, with only the characters that every format accepts.
   */
  protected string $text;

  /**
   * Constructor.
   *
   * Line breaks become "\n". Control characters are removed, because XML has no
   * way to write them.
   *
   * @throws \InvalidArgumentException
   *   If the text is not valid UTF-8.
   */
  public function __construct(string $text = self::DEFAULT) {
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    $text = preg_replace('/[^\n\t\x{20}-\x{7E}\x{A0}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text);

    if ($text === NULL) {
      throw new \InvalidArgumentException('The text of a dummy file must be valid UTF-8.');
    }

    $this->text = $text;
  }

  /**
   * Get the plain text.
   */
  #[\Override]
  public function __toString(): string {
    return $this->text;
  }

  /**
   * Escape the text for XML or HTML content.
   *
   * @param string $line_break
   *   Markup to write in place of each line break.
   */
  public function toXml(string $line_break = "\n"): string {
    return str_replace("\n", $line_break, htmlspecialchars($this->text, ENT_XML1 | ENT_QUOTES, 'UTF-8'));
  }

  /**
   * Split the text into lines, and break at spaces where possible.
   *
   * @param int<1, max> $columns
   *   Most characters in a line.
   *
   * @return non-empty-list<string>
   *   The lines, without tabs.
   */
  public function wrap(int $columns): array {
    $text = str_replace("\t", ' ', $this->text);
    $text = (string) preg_replace(sprintf('/(.{1,%1$d})(?: +|\n|\z)|(.{%1$d})/u', $columns), "$1$2\n", $text);

    return explode("\n", rtrim($text, "\n"));
  }

  /**
   * Get the number of characters in the longest word.
   */
  public function getLongestWord(): int {
    return max(array_map(static fn(string $word): int => mb_strlen($word, 'UTF-8'), preg_split('/\s+/', $this->text) ?: ['']));
  }

  /**
   * Convert a line to a single-byte encoding.
   *
   * A character that the encoding does not have becomes a question mark.
   */
  public static function encode(string $line, string $encoding): string {
    return (string) preg_replace_callback('/[^\x20-\x7E]/u', static function (array $matches) use ($encoding): string {
      $character = (string) @mb_convert_encoding($matches[0], $encoding, 'UTF-8');

      return strlen($character) === 1 ? $character : '?';
    }, $line);
  }

}
