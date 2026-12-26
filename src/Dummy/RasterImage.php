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
   * How much of an original to read for its size, in bytes, if it is not JPEG.
   */
  protected const int MAX_READ = 65536;

  /**
   * Most segments of a JPEG to skip before the one with its size.
   */
  protected const int MAX_SEGMENTS = 10000;

  /**
   * Markers of the JPEG segments that have the size: all kinds of frames.
   */
  protected const array JPEG_FRAMES = [0xC0, 0xC1, 0xC2, 0xC3, 0xC5, 0xC6, 0xC7, 0xC9, 0xCA, 0xCB, 0xCD, 0xCE, 0xCF];

  /**
   * Markers of the end of a JPEG and of the start of its pixels.
   */
  protected const array JPEG_ENDS = [0xD9, 0xDA];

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
    $handle = OriginalFile::open($path);

    if ($handle === NULL) {
      return [0, 0];
    }

    try {
      $start = (string) @fread($handle, 3);

      if ($start === "\xFF\xD8\xFF") {
        return $this->readJpegSize($handle);
      }

      $start .= @stream_get_contents($handle, self::MAX_READ - strlen($start));
    }
    finally {
      fclose($handle);
    }

    // PHP can read more formats, but it loads the whole image for some of them.
    if (!preg_match('/^(?:\x89PNG\r\n\x1A\n|GIF8|RIFF.{4}WEBP|\0{3}.ftypavi[fs])/s', $start)) {
      return [0, 0];
    }

    // The size of these formats is always near the start.
    $size = @getimagesizefromstring($start);

    return $size === FALSE ? [0, 0] : [$size[0], $size[1]];
  }

  /**
   * Read the width and height of a JPEG from its frame.
   *
   * A JPEG can have any number of segments with a color profile or a preview
   * before its frame. They are skipped, and not held in memory.
   *
   * @param resource $handle
   *   The open file.
   *
   * @return array{int, int}
   *   The width and height, or zeros if they cannot be read.
   */
  protected function readJpegSize(mixed $handle): array {
    // The first 2 bytes are the marker of the start.
    fseek($handle, 2);
    $skipped = 0;

    for ($segment = 0; $segment < self::MAX_SEGMENTS; $segment++) {
      $marker = $this->readJpegMarker($handle, $skipped);

      if ($marker === NULL || in_array($marker, self::JPEG_ENDS, TRUE)) {
        break;
      }

      $header = (string) @fread($handle, 7);
      $length = strlen($header) < 2 ? 0 : (ord($header[0]) << 8) + ord($header[1]);

      if ($length < 2) {
        break;
      }

      if (in_array($marker, self::JPEG_FRAMES, TRUE)) {
        // The length, 1 byte with the color depth, the height and the width.
        $size = strlen($header) === 7 ? unpack('nheight/nwidth', $header, 3) : FALSE;

        return $size === FALSE ? [0, 0] : [$size['width'], $size['height']];
      }

      fseek($handle, $length - strlen($header), SEEK_CUR);
    }

    return [0, 0];
  }

  /**
   * Find the next marker of a JPEG.
   *
   * @param resource $handle
   *   The open file.
   * @param int $skipped
   *   The number of bytes that were read to find markers, for the whole file.
   *
   * @return int|null
   *   The code of the marker, or NULL if there is none.
   */
  protected function readJpegMarker(mixed $handle, int &$skipped): ?int {
    $is_started = FALSE;

    // Some programs leave other bytes between 2 segments.
    for (; $skipped < self::MAX_READ; $skipped++) {
      $byte = @fgetc($handle);

      if ($byte === FALSE) {
        return NULL;
      }

      if ($is_started && $byte !== "\xFF") {
        return ord($byte);
      }

      $is_started = $byte === "\xFF";
    }

    return NULL;
  }

  /**
   * Get the memory that an image can use, in bytes.
   */
  protected function getAvailableMemory(): int {
    $limit = ini_parse_quantity(ini_get('memory_limit'));

    return $limit > 0 ? min(self::MAX_MEMORY, $limit - memory_get_usage(TRUE) - self::RESERVED_MEMORY) : self::MAX_MEMORY;
  }

}
