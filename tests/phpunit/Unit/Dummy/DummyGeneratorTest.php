<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Unit\Dummy;

use Dom\HTMLDocument;
use AlexSkrypnyk\File\File;
use AlexSkrypnyk\PhpunitHelpers\UnitTestCase;
use DrevOps\Sanitizer\Dummy\DummyGenerator;
use DrevOps\Sanitizer\Dummy\RasterImage;
use DrevOps\Sanitizer\Dummy\SvgImage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

/**
 * Unit test for the dummy file generators.
 */
#[CoversClass(DummyGenerator::class)]
#[CoversClass(RasterImage::class)]
#[CoversClass(SvgImage::class)]
#[Group('dummy')]
final class DummyGeneratorTest extends UnitTestCase {

  protected const string MARK = 'ORIGINAL-CONTENT';

  #[DataProvider('dataProviderImageKeepsSize')]
  #[Group('gd')]
  #[RequiresPhpExtension('gd')]
  public function testImageKeepsSize(string $name, string $original_format, int $width, int $height, string $expected_type): void {
    $dummy = $this->generate($name, self::createImage($original_format, $width, $height));

    $size = getimagesizefromstring($dummy);
    $this->assertIsArray($size);
    $this->assertSame([$width, $height, $expected_type], [$size[0], $size[1], $size['mime']]);

    $image = imagecreatefromstring($dummy);
    $this->assertInstanceOf(\GdImage::class, $image);

    foreach ([[0, 0], [$width - 1, $height - 1]] as [$x, $y]) {
      $color = imagecolorsforindex($image, (int) imagecolorat($image, $x, $y));
      $this->assertEqualsWithDelta(204, $color['red'], 2);
      $this->assertEqualsWithDelta(204, $color['green'], 2);
      $this->assertEqualsWithDelta(204, $color['blue'], 2);
    }
  }

  public static function dataProviderImageKeepsSize(): \Iterator {
    yield 'png' => ['a.png', 'png', 321, 123, 'image/png'];
    yield 'jpg' => ['a.jpg', 'jpeg', 321, 123, 'image/jpeg'];
    yield 'jpeg' => ['a.jpeg', 'jpeg', 5, 7, 'image/jpeg'];
    yield 'gif' => ['a.gif', 'gif', 321, 123, 'image/gif'];
    yield 'webp' => ['a.webp', 'webp', 321, 123, 'image/webp'];
    yield 'uppercase extension' => ['A.PNG', 'png', 20, 10, 'image/png'];
    yield 'derivative with 2 extensions' => ['a.jpg.webp', 'webp', 20, 10, 'image/webp'];
    yield 'content of another format' => ['a.png', 'jpeg', 20, 10, 'image/png'];
    yield '1 pixel' => ['a.webp', 'webp', 1, 1, 'image/webp'];
  }

  #[DataProvider('dataProviderImageWithoutUsableSize')]
  public function testImageWithoutUsableSize(string $name, ?string $content): void {
    $memory = memory_get_usage();
    memory_reset_peak_usage();

    $dummy = $this->generate($name, $content);

    $this->assertLessThan(4 * 1024 * 1024, memory_get_peak_usage() - $memory);
    $size = getimagesizefromstring($dummy);
    $this->assertIsArray($size);
    $this->assertSame([100, 100], [$size[0], $size[1]]);
    $this->assertStringNotContainsString(self::MARK, $dummy);
  }

  public static function dataProviderImageWithoutUsableSize(): \Iterator {
    yield 'missing file' => ['a.png', NULL];
    yield 'empty file' => ['a.png', ''];
    yield 'not an image' => ['a.jpg', self::MARK];
    yield 'signature only' => ['a.png', "\x89PNG\r\n\x1A\n"];
    yield 'broken jpg' => ['a.jpg', "\xFF\xD8\xFF" . self::MARK];
    yield 'broken gif' => ['a.gif', 'GIF89a'];
    yield 'broken webp' => ['a.webp', "RIFF\0\0\0\0WEBP" . self::MARK];
    yield 'zero size' => ['a.png', self::createPngHeader(0, 0)];
    yield 'huge area' => ['a.png', self::createPngHeader(900000, 900000)];
    yield 'huge area, jpg' => ['a.jpg', self::createPngHeader(60000, 60000)];
    yield 'area just over the limit' => ['a.png', self::createPngHeader(10000, 5001)];
    yield 'many rows' => ['a.png', self::createPngHeader(1, 2000000000)];
    yield 'side too long for gif' => ['a.gif', self::createPngHeader(65536, 1)];
    yield 'side too long for jpg' => ['a.jpg', self::createPngHeader(65501, 1)];
    yield 'side too long for webp' => ['a.webp', self::createPngHeader(16384, 1)];
    yield 'large file without line breaks' => ['a.png', str_repeat('x', 8 * 1024 * 1024)];
    yield 'compressed flash file' => ['a.png', "CWS\x08" . pack('V', 1 << 30) . gzcompress(str_repeat("\0", 8 * 1024 * 1024))];
  }

  #[Group('gd')]
  #[RequiresPhpExtension('gd')]
  public function testImageMetadataIsDropped(): void {
    $exif = "Exif\0\0" . self::MARK;
    $jpg = substr_replace(self::createImage('jpeg', 40, 30), "\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif, 2, 0);
    $this->assertIsArray(getimagesizefromstring($jpg));

    $dummy = $this->generate('a.jpg', $jpg);

    $this->assertSame([40, 30], array_slice((array) getimagesizefromstring($dummy), 0, 2));
    $this->assertStringNotContainsString(self::MARK, $dummy);
    $this->assertStringNotContainsString('Exif', $dummy);
  }

  #[DataProvider('dataProviderSvg')]
  public function testSvg(string $content, string $expected_width, string $expected_height, bool $is_compressed = FALSE): void {
    $dummy = $this->generate($is_compressed ? 'a.svgz' : 'a.svg', $is_compressed ? (string) gzencode($content) : $content);

    if ($is_compressed) {
      $dummy = (string) gzdecode($dummy);
    }

    $document = new \DOMDocument();
    $this->assertTrue($document->loadXML($dummy));
    $root = $document->documentElement;
    $this->assertInstanceOf(\DOMElement::class, $root);
    $this->assertSame(['http://www.w3.org/2000/svg', 'svg'], [$root->namespaceURI, $root->localName]);
    $this->assertSame([$expected_width, $expected_height], [$root->getAttribute('width'), $root->getAttribute('height')]);
    $this->assertFalse($root->hasChildNodes());
    $this->assertCount(2, $root->attributes);
    $this->assertStringNotContainsString(self::MARK, $dummy);
  }

  public static function dataProviderSvg(): \Iterator {
    yield 'pixels' => ['<svg width="640" height="480"><title>' . self::MARK . '</title></svg>', '640', '480'];
    yield 'units, single quotes' => ["<svg width='21cm'\n height = '29.7cm'></svg>", '21cm', '29.7cm'];
    yield 'long decimals' => ['<svg width="210.123456789mm" height="1.5">', '210.123mm', '1.5'];
    yield 'scientific notation' => ['<svg width="2e2" height="1.5E+1em"/>', '200', '15em'];
    yield 'no digits before the decimal point' => ['<svg width="+.5in" height="1em"/>', '0.5in', '1em'];
    yield 'out of range' => ['<svg width="1e999" height="4"/>', '100', '100'];
    yield 'negative' => ['<svg width="-5" height="4"/>', '100', '100'];
    yield 'view box' => ['<svg viewBox="0 0 24 12.5"/>', '24', '12.5'];
    yield 'view box with commas' => ['<svg viewBox="0,0, 24,12"/>', '24', '12'];
    yield 'relative size with a view box' => ['<svg width="100%" height="100%" viewBox="0 0 24 12"/>', '24', '12'];
    yield 'prefixed root' => ['<?xml version="1.0"?><svg:svg xmlns:svg="http://www.w3.org/2000/svg" width="3" height="4"/>', '3', '4'];
    yield 'root in a comment' => ['<!-- <svg width="1" height="1"> --><svg width="3" height="4"/>', '3', '4'];
    yield 'sizes in another attribute' => ['<svg data-a="> width=\'1\' height=\'1\'" stroke-width="9" width="3" height="4"/>', '3', '4'];
    yield 'compressed' => ['<svg width="3" height="4"/>', '3', '4', TRUE];
    yield 'compressed without a size' => ['', '100', '100', TRUE];
    yield 'no size' => ['<svg/>', '100', '100'];
    yield 'text as a size' => ['<svg width="' . self::MARK . '" height="4"/>', '100', '100'];
    yield 'too many digits' => ['<svg width="12345678901" height="4"/>', '100', '100'];
    yield 'entity as a size' => ['<!DOCTYPE svg [<!ENTITY w "5">]><svg width="&w;" height="4"/>', '100', '100'];
    yield 'unclosed root' => ['<svg width="3" height="4', '100', '100'];
    yield 'not a drawing' => [self::MARK, '100', '100'];
    yield 'root after the part that is read' => [str_repeat(' ', 70000) . '<svg width="3" height="4"/>', '100', '100'];
  }

  #[DataProvider('dataProviderFixedDummy')]
  public function testFixedDummy(string $name, string $expected_type): void {
    $dummy = $this->generate($name, self::MARK);

    $this->assertSame($expected_type, (new \finfo(FILEINFO_MIME_TYPE))->buffer($dummy));
    $this->assertStringNotContainsString(self::MARK, $dummy);
    $this->assertSame($dummy, $this->generate('missing-' . $name, NULL), 'The original is not used.');
    $this->assertLessThan(20000, strlen($dummy));
  }

  public static function dataProviderFixedDummy(): \Iterator {
    yield 'pdf' => ['a.pdf', 'application/pdf'];
    yield 'rtf' => ['a.rtf', 'text/rtf'];
    yield 'avi' => ['a.avi', 'video/x-msvideo'];
    yield 'flac' => ['a.flac', 'audio/flac'];
    yield 'mp4' => ['a.mp4', 'video/mp4'];
    yield 'm4v' => ['a.m4v', 'video/mp4'];
    yield 'mov' => ['a.mov', 'video/quicktime'];
    yield 'webm' => ['a.webm', 'video/webm'];
    yield 'gz' => ['a.sql.gz', 'application/gzip'];
    yield 'bz2' => ['a.bz2', 'application/x-bzip2'];
    yield 'rar' => ['a.rar', 'application/x-rar'];
    yield '7z' => ['a.7z', 'application/x-7z-compressed'];
    yield 'tar' => ['a.tar', 'application/x-tar'];
    yield 'xz' => ['a.xz', 'application/x-xz'];
  }

  #[DataProvider('dataProviderOfficeDummy')]
  public function testOfficeDummy(string $extension, string $part, string $expected_type): void {
    $zip = $this->openZip($this->generate('a.' . $extension, self::MARK));

    $this->assertStringContainsString($expected_type, (string) $zip->getFromName($part === 'content.xml' ? 'mimetype' : '[Content_Types].xml'));

    $document = new \DOMDocument();
    $this->assertTrue($document->loadXML((string) $zip->getFromName($part)));
    $this->assertStringContainsString('This is a dummy file.', $document->textContent);
  }

  public static function dataProviderOfficeDummy(): \Iterator {
    yield 'docx' => ['docx', 'word/document.xml', 'wordprocessingml.document.main+xml'];
    yield 'docm' => ['docm', 'word/document.xml', 'ms-word.document.macroEnabled.main+xml'];
    yield 'dotx' => ['dotx', 'word/document.xml', 'wordprocessingml.template.main+xml'];
    yield 'xlsx' => ['xlsx', 'xl/sharedStrings.xml', 'spreadsheetml.sheet.main+xml'];
    yield 'xlsm' => ['xlsm', 'xl/sharedStrings.xml', 'ms-excel.sheet.macroEnabled.main+xml'];
    yield 'xltx' => ['xltx', 'xl/sharedStrings.xml', 'spreadsheetml.template.main+xml'];
    yield 'pptx' => ['pptx', 'ppt/slides/slide1.xml', 'presentationml.presentation.main+xml'];
    yield 'pptm' => ['pptm', 'ppt/slides/slide1.xml', 'ms-powerpoint.presentation.macroEnabled.main+xml'];
    yield 'ppsx' => ['ppsx', 'ppt/slides/slide1.xml', 'presentationml.slideshow.main+xml'];
    yield 'potx' => ['potx', 'ppt/slides/slide1.xml', 'presentationml.template.main+xml'];
    yield 'odt' => ['odt', 'content.xml', 'opendocument.text'];
    yield 'ods' => ['ods', 'content.xml', 'opendocument.spreadsheet'];
    yield 'odp' => ['odp', 'content.xml', 'opendocument.presentation'];
    yield 'odg' => ['odg', 'content.xml', 'opendocument.graphics'];
  }

  public function testArchiveDummy(): void {
    $text = "This is a dummy file.\n";

    $this->assertSame($text, $this->openZip($this->generate('a.zip', NULL))->getFromName('dummy.txt'));
    $this->assertSame($text, gzdecode($this->generate('a.gz', NULL)));

    foreach (['a.tar', 'a.tar.gz', 'a.tgz'] as $name) {
      $archive = self::$tmp . '/read-' . $name;
      File::dump($archive, $this->generate($name, NULL));
      $this->assertSame($text, File::read('phar://' . $archive . '/dummy.txt'), $name);
    }
  }

  #[DataProvider('dataProviderTextDummy')]
  public function testTextDummy(string $name, string $expected): void {
    $this->assertSame($expected, $this->generate($name, self::MARK));
  }

  public static function dataProviderTextDummy(): \Iterator {
    yield 'txt' => ['a.txt', "This is a dummy file.\n"];
    yield 'log' => ['a.log', "This is a dummy file.\n"];
    yield 'csv' => ['a.csv', "dummy\n"];
    yield 'json' => ['a.json', "{}\n"];
    yield 'yaml' => ['a.yaml', "{}\n"];
    yield 'unknown extension' => ['a.dat', ''];
    yield 'no extension' => ['a', ''];
    yield 'dot at the end' => ['a.', ''];
    yield 'hidden file' => ['.htaccess', ''];
    yield 'extension in a directory name' => ['a.txt/b', ''];
    yield 'unknown compression of a tar' => ['a.tar.dat', ''];
  }

  #[DataProvider('dataProviderXmlDummy')]
  public function testXmlDummy(string $extension): void {
    $document = new \DOMDocument();

    $this->assertTrue($document->loadXML($this->generate('a.' . $extension, self::MARK)));
  }

  public static function dataProviderXmlDummy(): \Iterator {
    yield 'xml' => ['xml'];
    yield 'fodt' => ['fodt'];
    yield 'fods' => ['fods'];
    yield 'fodp' => ['fodp'];
    yield 'fodg' => ['fodg'];
  }

  public function testHtmlDummy(): void {
    $document = HTMLDocument::createFromString($this->generate('a.htm', self::MARK));

    $this->assertSame('Dummy', $document->title);
  }

  /**
   * Generate the dummy of an original file with the given content.
   */
  protected function generate(string $name, ?string $content): string {
    $path = self::$tmp . '/original/' . $name;

    if ($content !== NULL) {
      File::dump($path, $content);
    }

    return (new DummyGenerator())->generate($path);
  }

  protected function openZip(string $content): \ZipArchive {
    $path = self::$tmp . '/dummy.zip';
    File::dump($path, $content);
    $zip = new \ZipArchive();
    $this->assertTrue($zip->open($path, \ZipArchive::CHECKCONS));

    return $zip;
  }

  protected static function createImage(string $format, int $width, int $height): string {
    $image = imagecreatetruecolor(max(1, $width), max(1, $height));
    ob_start();
    match ($format) {
      'gif' => imagegif($image),
      'jpeg' => imagejpeg($image),
      'webp' => imagewebp($image),
      default => imagepng($image),
    };

    return (string) ob_get_clean();
  }

  /**
   * Create the start of a PNG image that declares a size.
   */
  protected static function createPngHeader(int $width, int $height): string {
    $chunk = 'IHDR' . pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0);

    return "\x89PNG\r\n\x1A\n" . pack('N', 13) . $chunk . pack('N', crc32($chunk));
  }

}
