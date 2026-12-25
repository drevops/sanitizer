<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Dummy;

/**
 * Creates an empty SVG drawing with the size of an original drawing.
 */
class SvgImage {

  /**
   * How much of the original to search for the root element, in bytes.
   */
  protected const int MAX_READ = 65536;

  /**
   * Largest width or height to accept, in any unit.
   */
  protected const int MAX_LENGTH = 9999999;

  /**
   * Create an empty drawing.
   *
   * @param string $path
   *   Path to the original drawing, either plain or compressed with gzip.
   *
   * @return string|null
   *   The drawing, or NULL if the original has no readable size.
   */
  public function create(string $path): ?string {
    $size = $this->readSize($path);

    if ($size === NULL) {
      return NULL;
    }

    return sprintf('<svg xmlns="http://www.w3.org/2000/svg" width="%s" height="%s"/>', ...$size) . PHP_EOL;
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
    // Opening a named pipe blocks until something writes to it.
    $content = is_file($path) ? (string) @file_get_contents('compress.zlib://' . $path, FALSE, NULL, 0, self::MAX_READ) : '';
    $content = (string) preg_replace('/<!--.*?-->/s', '', $content);

    if (!preg_match('/<(?:[\w-]+:)?svg(?=[\s>\/])((?:[^>"\']++|"[^"]*+"|\'[^\']*+\')*+)>/', $content, $root)) {
      return NULL;
    }

    preg_match_all('/([\w:.-]+)\s*=\s*(?|"([^"]*)"|\'([^\']*)\')/', $root[1], $matches);
    $attributes = array_combine($matches[1], $matches[2]);
    $view_box = preg_split('/[\s,]+/', trim($attributes['viewBox'] ?? '')) ?: [];

    return $this->parseSize($attributes['width'] ?? '', $attributes['height'] ?? '')
      ?? $this->parseSize($view_box[2] ?? '', $view_box[3] ?? '');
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
