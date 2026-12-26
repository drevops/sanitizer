<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Dummy;

/**
 * Creates a small file of a text format.
 */
class TextFile {

  /**
   * Create a file that contains the text.
   *
   * @param string $format
   *   Format to create: "csv", "html", "json", "rtf", "txt", "xml" or "yml".
   * @param \DrevOps\Sanitizer\Dummy\DummyText $text
   *   The text.
   *
   * @throws \UnhandledMatchError
   *   If the format is unknown.
   */
  public function create(string $format, DummyText $text): string {
    $content = match ($format) {
      'csv' => '"' . str_replace('"', '""', (string) $text) . '"',
      'html' => "<!DOCTYPE html>\n<html lang=\"en\"><head><meta charset=\"utf-8\"><title>Dummy</title></head><body><p>" . $text->toXml('<br>') . '</p></body></html>',
      'json' => '{"dummy": ' . $this->quote($text) . '}',
      'rtf' => '{\rtf1\ansi\deff0{\fonttbl{\f0 Arial;}}\f0\fs24 ' . $this->escapeRtf($text) . '\par}',
      'txt' => (string) $text,
      'xml' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<dummy>" . $text->toXml() . '</dummy>',
      // A JSON string is also a double-quoted YAML string.
      'yml' => 'dummy: ' . $this->quote($text),
    };

    return $content . "\n";
  }

  /**
   * Write the text as a JSON string.
   */
  protected function quote(DummyText $text): string {
    // YAML has no surrogate pairs, so characters are not written as escapes.
    return json_encode((string) $text, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
  }

  /**
   * Escape the text for RTF.
   */
  protected function escapeRtf(DummyText $text): string {
    $escaped = strtr((string) $text, ['\\' => '\\\\', '{' => '\{', '}' => '\}', "\n" => '\line ', "\t" => '\tab ']);

    return (string) preg_replace_callback('/[^\x00-\x7F]/u', static function (array $matches): string {
      // RTF takes UTF-16 code units as signed 16-bit numbers.
      $units = unpack('n*', mb_convert_encoding($matches[0], 'UTF-16BE', 'UTF-8')) ?: [];

      return implode('', array_map(static fn(int $unit): string => '\u' . ($unit > 32767 ? $unit - 65536 : $unit) . '?', $units));
    }, $escaped);
  }

}
