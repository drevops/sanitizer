<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Dummy;

/**
 * Creates a PDF document with 1 page.
 */
class PdfDocument {

  /**
   * Size of an A4 page and its margin, in points.
   */
  protected const int PAGE_WIDTH = 595;
  protected const int PAGE_HEIGHT = 842;
  protected const int MARGIN = 72;

  /**
   * Font sizes to try, in points.
   */
  protected const array FONT_SIZES = [24, 12, 8];

  /**
   * Width of every Courier character, as a part of the font size.
   */
  protected const float CHARACTER_WIDTH = 0.6;

  /**
   * Height of a line, as a part of the font size.
   */
  protected const float LINE_HEIGHT = 1.2;

  /**
   * Create a document that shows the text.
   *
   * Courier is a standard font, so it does not have to be embedded. It has only
   * the characters of Windows-1252. A text that does not fit on the page in the
   * smallest font is cut off.
   */
  public function create(DummyText $text): string {
    $lines = [];
    $font_size = 0;

    foreach (self::FONT_SIZES as $font_size) {
      $columns = max(1, (int) floor((self::PAGE_WIDTH - 2 * self::MARGIN) / ($font_size * self::CHARACTER_WIDTH)));
      $max_lines = (int) floor((self::PAGE_HEIGHT - 2 * self::MARGIN) / ($font_size * self::LINE_HEIGHT));
      $lines = $text->wrap($columns);

      if (count($lines) <= $max_lines) {
        break;
      }

      $lines = array_slice($lines, 0, $max_lines);
    }

    $operators = array_map(static fn(string $line): string => '(' . addcslashes(DummyText::encode($line, 'Windows-1252'), '\\()') . ") Tj T*\n", $lines);
    $stream = sprintf("BT /F1 %d Tf %.1F TL %d %d Td\n%sET", $font_size, $font_size * self::LINE_HEIGHT, self::MARGIN, self::PAGE_HEIGHT - self::MARGIN - $font_size, implode('', $operators));

    return $this->build([
      '<< /Type /Catalog /Pages 2 0 R >>',
      '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
      sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %d %d] /Resources << /Font << /F1 5 0 R >> >> /Contents 4 0 R >>', self::PAGE_WIDTH, self::PAGE_HEIGHT),
      sprintf("<< /Length %d >>\nstream\n%s\nendstream", strlen($stream), $stream),
      '<< /Type /Font /Subtype /Type1 /BaseFont /Courier /Encoding /WinAnsiEncoding >>',
    ]);
  }

  /**
   * Write the objects, and the table with the position of each one.
   *
   * @param list<string> $objects
   *   The objects, numbered from 1. The first one is the catalog.
   */
  protected function build(array $objects): string {
    // Bytes above 127 in a comment mark the file as binary.
    $content = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
    $table = "0000000000 65535 f \n";

    foreach ($objects as $index => $object) {
      $table .= sprintf("%010d 00000 n \n", strlen($content));
      $content .= sprintf("%d 0 obj\n%s\nendobj\n", $index + 1, $object);
    }

    $size = count($objects) + 1;

    return $content . sprintf("xref\n0 %d\n%strailer\n<< /Size %d /Root 1 0 R >>\nstartxref\n%d\n%%%%EOF\n", $size, $table, $size, strlen($content));
  }

}
