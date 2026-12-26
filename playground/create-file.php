<?php

/**
 * @file
 * Creates a file with invented content for a scenario.
 *
 * Usage: php create-file.php <path> <text> [<width> <height>]
 *
 * The extension of the path sets the type: "docx", "jpg", "pdf", "png" or
 * "zip". The width and height are only for images.
 */

declare(strict_types=1);

use DrevOps\Sanitizer\Dummy\DummyText;
use DrevOps\Sanitizer\Dummy\OfficeDocument;
use DrevOps\Sanitizer\Dummy\PdfDocument;
use DrevOps\Sanitizer\Dummy\ZipFile;

require __DIR__ . '/../vendor/autoload.php';

/**
 * Draws a landscape with a caption.
 */
function create_photo(string $extension, string $caption, int $width, int $height): string {
  if (!extension_loaded('gd')) {
    throw new \RuntimeException('Install the "gd" extension of PHP to create the photos.');
  }

  $image = imagecreatetruecolor(max(1, $width), max(1, $height));

  if ($image === FALSE) {
    throw new \RuntimeException('PHP cannot create the photo.');
  }

  $horizon = intdiv($height * 2, 3);
  imagefilledrectangle($image, 0, 0, $width, $height, (int) imagecolorallocate($image, 120, 190, 240));
  imagefilledellipse($image, intdiv($width * 3, 4), intdiv($height, 4), intdiv($height, 5), intdiv($height, 5), (int) imagecolorallocate($image, 255, 215, 80));
  imagefilledellipse($image, intdiv($width, 3), $height, $width, $height - intdiv($horizon, 2), (int) imagecolorallocate($image, 60, 140, 80));
  imagestring($image, 5, 10, 10, $caption, (int) imagecolorallocate($image, 20, 30, 60));

  ob_start();
  $extension === 'png' ? imagepng($image) : imagejpeg($image);

  return (string) ob_get_clean();
}

[, $path, $text] = $argv;
$extension = pathinfo($path, PATHINFO_EXTENSION);

$content = match ($extension) {
  'docx' => (new OfficeDocument())->create('docx', (string) file_get_contents(__DIR__ . '/../resources/dummies/dummy.docx'), new DummyText($text)),
  'jpg', 'png' => create_photo($extension, $text, (int) ($argv[3] ?? 640), (int) ($argv[4] ?? 400)),
  'pdf' => (new PdfDocument())->create(new DummyText($text)),
  'zip' => (new ZipFile())->create(['members.txt' => $text . "\n"]),
  default => throw new \InvalidArgumentException(sprintf('Unknown type of file: "%s".', $extension)),
};

if (file_put_contents($path, $content) === FALSE) {
  throw new \RuntimeException(sprintf('Cannot write "%s".', $path));
}
