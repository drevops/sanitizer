<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Report;

/**
 * What a complete run did, in names and numbers.
 *
 * The report is shown to the user, so it never contains credentials or values
 * from the source data.
 */
class Report {

  /**
   * Matches the characters that control a terminal or the order of a text.
   *
   * They are the control characters, the line and paragraph separators, and the
   * marks that change the direction of a text.
   */
  protected const string CONTROLS = '/[\p{Cc}\x{061C}\x{200E}\x{200F}\x{2028}-\x{202E}\x{2066}-\x{2069}]/u';

  /**
   * The lines of the report.
   *
   * @var list<string>
   */
  protected array $lines = [];

  /**
   * What the user has to check after the run.
   *
   * @var list<string>
   */
  protected array $warnings = [];

  /**
   * Add a number.
   */
  public function addCount(string $label, int $count): static {
    $this->lines[] = sprintf('%s: %d', $label, $count);

    return $this;
  }

  /**
   * Add a sorted list of names, after their number.
   *
   * @param string $label
   *   What the names are.
   * @param array<array-key, list<string>> $names
   *   The names of the parts of each item, such as the columns of a table,
   *   keyed by the name of the item. An item without parts has an empty list.
   */
  public function addNames(string $label, array $names): static {
    $this->addCount($label, count($names));
    ksort($names, SORT_STRING);

    foreach ($names as $name => $parts) {
      sort($parts, SORT_STRING);
      $this->lines[] = '  ' . self::escapeControls($name . ($parts === [] ? '' : ': ' . implode(', ', $parts)));
    }

    return $this;
  }

  /**
   * Make control characters visible.
   *
   * Names come from the source data. A control character in one could add a
   * false line to the report or send a command to the terminal.
   */
  public static function escapeControls(string $text): string {
    $escape = static function (array $matches): string {
      $code = strlen($matches[0]) === 1 ? ord($matches[0]) : mb_ord($matches[0], 'UTF-8');

      return $code > 0xFF ? sprintf('\u{%X}', $code) : sprintf('\x%02X', $code);
    };

    // Some terminals read a byte that is not valid UTF-8 as a control
    // character.
    return preg_replace_callback(static::CONTROLS, $escape, $text) ?? (string) preg_replace_callback('/[^\x20-\x7E]/', $escape, $text);
  }

  /**
   * Make control characters visible in a text of several lines.
   */
  public static function escapeLines(string $text): string {
    return implode("\n", array_map(static::escapeControls(...), explode("\n", $text)));
  }

  /**
   * Add a warning, which is not one of the lines.
   */
  public function addWarning(string $message): static {
    $this->warnings[] = $message;

    return $this;
  }

  /**
   * Get the warnings.
   *
   * @return list<string>
   *   The warnings, as plain text.
   */
  public function getWarnings(): array {
    return $this->warnings;
  }

  /**
   * Get the lines of the report.
   *
   * @return list<string>
   *   The lines, as plain text.
   */
  public function getLines(): array {
    return $this->lines;
  }

}
