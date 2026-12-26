<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Dummy;

/**
 * Creates an image with a text and the width and height of an original image.
 */
class RasterImage {

  /**
   * Largest width or height to create in each format.
   */
  protected const array MAX_SIDES = [
    // The AVIF library refuses to open an image with a longer side.
    'avif' => 32768,
    'gif' => 65535,
    'jpg' => 65500,
    'png' => 65535,
    'webp' => 16383,
  ];

  /**
   * Most memory to use for an image, in bytes.
   */
  protected const int MAX_MEMORY = 128 * 1024 * 1024;

  /**
   * Memory to leave free for the encoder and its output, in bytes.
   */
  protected const int RESERVED_MEMORY = 8 * 1024 * 1024;

  /**
   * Most pixels to draw. A larger size makes even a tiny original slow.
   */
  protected const int MAX_PIXELS = 50000000;

  /**
   * Size of a memory page, in bytes.
   */
  protected const int PAGE_SIZE = 4096;

  /**
   * Memory used for each image row in addition to its pixels, in bytes.
   */
  protected const int ROW_OVERHEAD = 32;

  /**
   * How much of an original to read for its size, in bytes, if it is AVIF.
   */
  protected const int MAX_AVIF_READ = 65536;

  /**
   * Empty space to keep around the text, in pixels.
   */
  protected const int MARGIN = 4;

  /**
   * Built-in fonts of GD, from the largest to the smallest.
   */
  protected const array FONTS = [5, 4, 3, 2, 1];

  /**
   * Get the width and height that the dummy of an image will have.
   *
   * @param string $path
   *   Path to the original image. Its real format can differ from $format.
   * @param string $format
   *   Format to create: "avif", "gif", "jpg", "png" or "webp".
   *
   * @return array{int<1, max>, int<1, max>}|null
   *   The width and height, or NULL if PHP cannot create an image of this
   *   format, or the original has no readable size or is too large.
   */
  public function measure(string $path, string $format): ?array {
    $is_true_color = $this->isTrueColor($format);

    if (!function_exists($is_true_color ? 'imagecreatetruecolor' : 'imagecreate') || !function_exists($format === 'jpg' ? 'imagejpeg' : 'image' . $format)) {
      return NULL;
    }

    [$width, $height] = $this->readSize($path);

    if ($width < 1 || $height < 1 || max($width, $height) > self::MAX_SIDES[$format] || $width * $height > self::MAX_PIXELS) {
      return NULL;
    }

    // A true color pixel takes 4 bytes, and the encoder makes its own copy. The
    // AVIF encoder takes about 15 bytes more, which PHP's own limit misses.
    $row_size = $width * match ($format) {
      'avif' => 20,
      'webp' => 8,
      default => 1,
    };
    // PHP allocates each row separately, and can round it up by almost a page
    // or, if it is smaller than a page, by less than its own size.
    $required_memory = $height * ($row_size + min($row_size, self::PAGE_SIZE) + self::ROW_OVERHEAD);

    return $required_memory > $this->getAvailableMemory() ? NULL : [$width, $height];
  }

  /**
   * Create a plain image, with the text in the middle if it fits.
   *
   * @param string $format
   *   Format to create: "avif", "gif", "jpg", "png" or "webp".
   * @param array{int<1, max>, int<1, max>} $size
   *   The width and height, from measure().
   * @param \DrevOps\Sanitizer\Dummy\DummyText $text
   *   The text to draw.
   *
   * @return string|null
   *   The image content, or NULL if PHP failed to create it.
   */
  public function create(string $format, array $size, DummyText $text): ?string {
    [$width, $height] = $size;
    $is_true_color = $this->isTrueColor($format);
    $image = $is_true_color ? imagecreatetruecolor($width, $height) : imagecreate($width, $height);

    if ($image === FALSE) {
      return NULL;
    }

    // The first allocated color fills a palette image.
    $color = (int) imagecolorallocate($image, 204, 204, 204);

    if ($is_true_color) {
      imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, $color);
    }

    $this->drawText($image, $text);

    ob_start();
    $is_created = match ($format) {
      'avif' => @imageavif($image),
      'gif' => imagegif($image),
      'jpg' => imagejpeg($image),
      'png' => imagepng($image),
      default => imagewebp($image),
    };
    $content = (string) ob_get_clean();

    return $is_created && $content !== '' ? $content : NULL;
  }

  /**
   * Tell whether the encoder of a format accepts only true color images.
   */
  protected function isTrueColor(string $format): bool {
    return in_array($format, ['avif', 'webp'], TRUE);
  }

  /**
   * Draw the text in the largest font that fits, or nothing if none fits.
   */
  protected function drawText(\GdImage $image, DummyText $text): void {
    $color = (int) imagecolorallocate($image, 64, 64, 64);
    $longest_word = $text->getLongestWord();

    foreach (self::FONTS as $font) {
      $character_width = imagefontwidth($font);
      $line_height = imagefontheight($font);
      $columns = intdiv(imagesx($image) - 2 * self::MARGIN, $character_width);

      if ($columns < max(1, $longest_word)) {
        continue;
      }

      $lines = $text->wrap($columns);
      $top = intdiv(imagesy($image) - count($lines) * $line_height, 2);

      if ($top < self::MARGIN) {
        continue;
      }

      foreach ($lines as $index => $line) {
        // The built-in fonts have only the characters of ISO-8859-2.
        $line = DummyText::encode($line, 'ISO-8859-2');
        $left = intdiv(imagesx($image) - strlen($line) * $character_width, 2);
        imagestring($image, $font, $left, $top + $index * $line_height, $line, $color);
      }

      return;
    }
  }

  /**
   * Read the width and height from the header of an image.
   *
   * @return array{int, int}
   *   The width and height, or zeros if they cannot be read.
   */
  protected function readSize(string $path): array {
    // Opening a named pipe blocks until something writes to it.
    $header = is_file($path) ? (string) @file_get_contents($path, FALSE, NULL, 0, 12) : '';

    // For content it does not recognize, getimagesize() falls back to formats
    // that it can only read by loading the whole file into memory.
    if (!preg_match('/^(?:\xFF\xD8\xFF|\x89PNG\r\n\x1A\n|GIF8|RIFF.{4}WEBP|\0{3}.ftypavi[fs])/s', $header)) {
      return [0, 0];
    }

    // A damaged AVIF image falls back to them too, but its size is always near
    // the start.
    $size = str_starts_with($header, "\0") ? @getimagesizefromstring((string) @file_get_contents($path, FALSE, NULL, 0, self::MAX_AVIF_READ)) : @getimagesize($path);

    return $size === FALSE ? [0, 0] : [$size[0], $size[1]];
  }

  /**
   * Get the memory that an image can use, in bytes.
   */
  protected function getAvailableMemory(): int {
    $limit = ini_parse_quantity(ini_get('memory_limit'));

    return $limit > 0 ? min(self::MAX_MEMORY, $limit - memory_get_usage(TRUE) - self::RESERVED_MEMORY) : self::MAX_MEMORY;
  }

}
