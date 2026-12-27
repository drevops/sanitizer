<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Dummy;

/**
 * Creates an SVG drawing with a text and the size of an original drawing.
 */
class SvgImage {

  /**
   * How much of the original to search for the root element, in bytes.
   */
  protected const int MAX_READ = 65536;

  /**
   * How much of a compressed original to decompress at a time, in bytes.
   *
   * The result can be 1000 times larger.
   */
  protected const int COMPRESSED_CHUNK = 512;

  /**
   * Largest width or height to accept, in any unit.
   */
  protected const int MAX_LENGTH = 9999999;

  /**
   * Width and height of a drawing if the original has no readable size.
   */
  protected const string DEFAULT_LENGTH = '100';

  /**
   * Most characters in a line of text.
   */
  protected const int COLUMNS = 40;

  /**
   * Size of a character and of the space around the text, in drawing units.
   */
  protected const int CHARACTER_WIDTH = 6;
  protected const int LINE_HEIGHT = 12;
  protected const int MARGIN = 6;

  /**
   * Get the width and height that the dummy of a drawing will have.
   *
   * @param string $path
   *   Path to the original drawing, either plain or compressed with gzip.
   *
   * @return array{string, string}
   *   The width and height, with their units.
   */
  public function measure(string $path): array {
    return $this->readSize($path) ?? [self::DEFAULT_LENGTH, self::DEFAULT_LENGTH];
  }

  /**
   * Create a drawing.
   *
   * The view box has the size of the text, so the text fits in any drawing.
   *
   * @param array{string, string} $size
   *   The width and height, from measure().
   * @param \DrevOps\Sanitizer\Dummy\DummyText $text
   *   The text to draw.
   */
  public function create(array $size, DummyText $text): string {
    [$width, $height] = $size;
    $lines = $text->wrap(self::COLUMNS);
    $content = '';

    foreach ($lines as $index => $line) {
      // The position of a line is its baseline.
      $content .= sprintf('<text x="%d" y="%d">%s</text>', self::MARGIN, self::MARGIN + $index * self::LINE_HEIGHT + 9, (new DummyText($line))->toXml());
    }

    $view_width = max(array_map(static fn(string $line): int => mb_strwidth($line, 'UTF-8'), $lines)) * self::CHARACTER_WIDTH + 2 * self::MARGIN;
    $view_height = count($lines) * self::LINE_HEIGHT + 2 * self::MARGIN;

    return sprintf('<svg xmlns="http://www.w3.org/2000/svg" width="%s" height="%s" viewBox="0 0 %d %d" font-family="monospace" font-size="10">%s</svg>', $width, $height, $view_width, $view_height, $content) . "\n";
  }

  /**
   * Read the width and height from the root element.
   *
   * The root element is matched as text. An XML parser would expand the
   * entities that the original declares.
   *
   * @return array{string, string}|null
   *   The width and height, or NULL if they cannot be read.
   */
  protected function readSize(string $path): ?array {
    $content = $this->removeComments($this->readStart($path));

    if (!preg_match('/<(?:[\w-]+:)?svg(?=[\s>\/])((?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+)>/', $content, $root)) {
      return NULL;
    }

    // Without the check before a name, a long name is read again from each of
    // its characters.
    preg_match_all('/(?<![\w:.-])([\w:.-]+)\s*=\s*(?|"([^"]*)"|\'([^\']*)\')/', $root[1], $matches);
    $attributes = array_combine($matches[1], $matches[2]);
    $view_box = preg_split('/[\s,]+/', trim($attributes['viewBox'] ?? '')) ?: [];

    return $this->parseSize($attributes['width'] ?? '', $attributes['height'] ?? '')
      ?? $this->parseSize($view_box[2] ?? '', $view_box[3] ?? '');
  }

  /**
   * Remove the comments, except one without an end.
   */
  protected function removeComments(string $content): string {
    $result = '';
    $position = 0;

    while (($start = strpos($content, '<!--', $position)) !== FALSE && ($end = strpos($content, '-->', $start + 4)) !== FALSE) {
      $result .= substr($content, $position, $start - $position);
      $position = $end + 3;
    }

    return $result . substr($content, $position);
  }

  /**
   * Read the start of a drawing, and decompress it if necessary.
   *
   * @return string
   *   The text, or an empty string if it cannot be read.
   */
  protected function readStart(string $path): string {
    $handle = OriginalFile::open($path);

    if ($handle === NULL) {
      return '';
    }

    try {
      $start = (string) @stream_get_contents($handle, self::MAX_READ);
    }
    finally {
      fclose($handle);
    }

    if (!str_starts_with($start, "\x1F\x8B")) {
      return $start;
    }

    $inflate = inflate_init(ZLIB_ENCODING_GZIP);

    if ($inflate === FALSE) {
      return '';
    }

    $content = '';

    // PHP has no limit for the size of the result, so it gets small parts.
    foreach (str_split($start, self::COMPRESSED_CHUNK) as $chunk) {
      $part = strlen($content) < self::MAX_READ ? @inflate_add($inflate, $chunk) : FALSE;

      if ($part === FALSE) {
        break;
      }

      $content .= $part;
    }

    return substr($content, 0, self::MAX_READ);
  }

  /**
   * Parse a width and height.
   *
   * @return array{string, string}|null
   *   The width and height, or NULL if either is not an absolute length.
   */
  protected function parseSize(string $width, string $height): ?array {
    $lengths = [];

    foreach ([$width, $height] as $value) {
      if (!preg_match('/^(\+?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?)(px|pt|pc|mm|cm|in|em|ex)?$/Di', trim($value), $matches)) {
        return NULL;
      }

      $length = round((float) $matches[1], 3);

      if ($length > self::MAX_LENGTH) {
        return NULL;
      }

      $lengths[] = $length . ($matches[2] ?? '');
    }

    return [$lengths[0], $lengths[1]];
  }

}
