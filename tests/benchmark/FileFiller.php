<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Benchmark;

use AlexSkrypnyk\File\File;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Fills a directory with made-up files, as in the files directory of a site.
 *
 * The same count always gives the same files. An image has a real header and
 * random bytes after it, because the app reads only the size of an image.
 */
class FileFiller {

  /**
   * The paths of 20 files. "%1$d" is a number, and "%2$02d" is a month.
   */
  protected const array PATHS = [
    '2026-%2$02d/photo-%1$d.jpg',
    '2026-%2$02d/photo-%1$d.jpg',
    '2026-%2$02d/photo-%1$d.jpg',
    '2026-%2$02d/photo-%1$d.jpg',
    'styles/large/public/2026-%2$02d/photo-%1$d.jpg',
    'styles/large/public/2026-%2$02d/photo-%1$d.jpg',
    'styles/large/public/2026-%2$02d/photo-%1$d.jpg',
    'styles/large/public/2026-%2$02d/photo-%1$d.jpg',
    'styles/thumbnail/public/2026-%2$02d/photo-%1$d.jpg',
    'styles/thumbnail/public/2026-%2$02d/photo-%1$d.jpg',
    'styles/thumbnail/public/2026-%2$02d/photo-%1$d.jpg',
    'styles/thumbnail/public/2026-%2$02d/photo-%1$d.jpg',
    'images/diagram-%1$d.png',
    'images/diagram-%1$d.png',
    'documents/2026-%2$02d/report-%1$d.pdf',
    'documents/2026-%2$02d/report-%1$d.pdf',
    'documents/2026-%2$02d/letter-%1$d.docx',
    'documents/2026-%2$02d/members-%1$d.csv',
    'css/css_%1$d.css',
    'js/js_%1$d.js',
  ];

  /**
   * The widths and heights of the images.
   */
  protected const array IMAGE_SIZES = [[100, 100], [220, 165], [480, 360], [640, 480], [800, 600], [1024, 768], [1280, 720], [1920, 1080]];

  /**
   * The smallest and the largest size of a file in bytes.
   */
  protected const array FILE_SIZES = [1000, 50000];

  /**
   * Fill a directory. Everything that it already has is removed.
   */
  public function fill(string $directory, int $count): void {
    File::remove($directory);
    $randomizer = new Randomizer(new Mt19937(1));

    for ($number = 0; $number < $count; $number++) {
      $path = sprintf(static::PATHS[$number % count(static::PATHS)], $number, $number % 12 + 1);
      [$width, $height] = static::IMAGE_SIZES[$randomizer->getInt(0, count(static::IMAGE_SIZES) - 1)];
      $header = $this->createHeader(pathinfo($path, PATHINFO_EXTENSION), $width, $height);
      File::dump($directory . '/' . $path, $header . $randomizer->getBytes(max(1, $randomizer->getInt(...static::FILE_SIZES))));
    }
  }

  /**
   * Create the header of an image, or nothing for another type of file.
   */
  protected function createHeader(string $extension, int $width, int $height): string {
    $png_header = 'IHDR' . pack('NNC5', $width, $height, 8, 2, 0, 0, 0);

    return match ($extension) {
      // The 3 color components follow the size.
      'jpg' => "\xFF\xD8\xFF\xC0" . pack('nCnnC', 17, 8, $height, $width, 3) . "\x01\x11\x00\x02\x11\x00\x03\x11\x00",
      'png' => "\x89PNG\r\n\x1A\n" . pack('N', 13) . $png_header . pack('N', crc32($png_header)),
      default => '',
    };
  }

}
