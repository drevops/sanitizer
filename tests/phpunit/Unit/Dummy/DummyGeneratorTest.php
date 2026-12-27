<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Unit\Dummy;

use Dom\HTMLDocument;
use AlexSkrypnyk\File\File;
use AlexSkrypnyk\PhpunitHelpers\UnitTestCase;
use DrevOps\Sanitizer\Dummy\DummyGenerator;
use DrevOps\Sanitizer\Dummy\DummyText;
use DrevOps\Sanitizer\Dummy\OfficeDocument;
use DrevOps\Sanitizer\Dummy\OriginalFile;
use DrevOps\Sanitizer\Dummy\PdfDocument;
use DrevOps\Sanitizer\Dummy\RasterImage;
use DrevOps\Sanitizer\Dummy\SvgImage;
use DrevOps\Sanitizer\Dummy\TarFile;
use DrevOps\Sanitizer\Dummy\TextFile;
use DrevOps\Sanitizer\Dummy\ZipFile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Symfony\Component\Yaml\Yaml;

/**
 * Unit test for the dummy file generators.
 */
#[CoversClass(DummyGenerator::class)]
#[CoversClass(DummyText::class)]
#[CoversClass(OfficeDocument::class)]
#[CoversClass(OriginalFile::class)]
#[CoversClass(PdfDocument::class)]
#[CoversClass(RasterImage::class)]
#[CoversClass(SvgImage::class)]
#[CoversClass(TarFile::class)]
#[CoversClass(TextFile::class)]
#[CoversClass(ZipFile::class)]
#[Group('dummy')]
final class DummyGeneratorTest extends UnitTestCase {

  protected const string MARK = 'ORIGINAL-CONTENT';

  /**
   * A text with the special characters of every format.
   */
  protected const string SPECIAL_TEXT = "A <b>\"dummy\"</b> & 'page' ]]> \\par {x} (y) $1 %d, #;\nŽluťoučký Привет € 😀";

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
    yield 'avif' => ['a.avif', 'avif', 321, 123, 'image/avif'];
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
    yield 'broken avif' => ['a.avif', "\0\0\0\x20ftypavif" . self::MARK];
    yield 'jpg with a wrong segment length' => ['a.jpg', "\xFF\xD8\xFF\xE0\0\x01"];
    yield 'jpg that ends in a segment' => ['a.jpg', "\xFF\xD8\xFF\xE0\xFF\xFFabc"];
    yield 'jpg that ends in the size' => ['a.jpg', "\xFF\xD8\xFF\xC0\0\x11\x08\0"];
    yield 'jpg without a size' => ['a.jpg', "\xFF\xD8\xFF\xE0\0\x02\xFF\xD9"];
    yield 'jpg with other bytes in place of a segment' => ['a.jpg', "\xFF\xD8\xFF\xE0\0\x02" . str_repeat('x', 8 * 1024 * 1024)];
    yield 'jpg with too many segments' => ['a.jpg', "\xFF\xD8" . str_repeat("\xFF\xE0\0\x02", 20000) . "\xFF\xC0\0\x11\x08\0\x1E\0\x28"];
    yield 'zero size' => ['a.png', self::createPngHeader(0, 0)];
    yield 'huge area' => ['a.png', self::createPngHeader(900000, 900000)];
    yield 'huge area, jpg' => ['a.jpg', self::createPngHeader(60000, 60000)];
    yield 'area just over the limit' => ['a.png', self::createPngHeader(10000, 5001)];
    yield 'many rows' => ['a.png', self::createPngHeader(1, 2000000000)];
    yield 'side too long for gif' => ['a.gif', self::createPngHeader(65536, 1)];
    yield 'side too long for jpg' => ['a.jpg', self::createPngHeader(65501, 1)];
    yield 'side too long for webp' => ['a.webp', self::createPngHeader(16384, 1)];
    yield 'area that needs too much memory for avif' => ['a.avif', self::createPngHeader(2700, 2700)];
    yield 'side too long for avif' => ['a.avif', self::createPngHeader(32769, 1)];
    yield 'large file without line breaks' => ['a.png', str_repeat('x', 8 * 1024 * 1024)];
    yield 'avif with a wrong box size' => ['a.avif', "\0\0\0\x04ftypavif" . str_repeat('x', 8 * 1024 * 1024)];
    yield 'compressed flash file with the type of avif' => ['a.avif', "CWS\x08ftypavif" . str_repeat('x', 8 * 1024 * 1024)];
    yield 'compressed flash file' => ['a.png', "CWS\x08" . pack('V', 1 << 30) . gzcompress(str_repeat("\0", 8 * 1024 * 1024))];
  }

  #[DataProvider('dataProviderJpegSegments')]
  #[Group('gd')]
  #[RequiresPhpExtension('gd')]
  public function testJpegSegments(string $segments): void {
    $original = substr_replace(self::createImage('jpeg', 40, 30), $segments, 2, 0);
    $memory = memory_get_usage();
    memory_reset_peak_usage();

    $dummy = $this->generate('a.jpg', $original);

    $this->assertLessThan(4 * 1024 * 1024, memory_get_peak_usage() - $memory);
    $this->assertSame([40, 30], array_slice((array) getimagesizefromstring($dummy), 0, 2));
  }

  public static function dataProviderJpegSegments(): \Iterator {
    yield 'large segments' => [str_repeat("\xFF\xE2\xFF\xFF" . str_repeat('x', 65533), 100)];
    yield 'many segments' => [str_repeat("\xFF\xE2\0\x02", 5000)];
    yield 'fill bytes' => [str_repeat("\xFF", 100)];
    yield 'other bytes between segments' => ["\xFF\xE2\0\x03abc\0"];
  }

  public function testOriginalIsReplacedWithPipe(): void {
    $path = self::$tmp . '/a.png';
    File::dump($path, self::createPngHeader(40, 30));
    // PHP remembers that the path is a file, as it can between 2 calls.
    $this->assertTrue(is_file($path));
    exec(sprintf('rm %1$s && mkfifo %1$s', escapeshellarg($path)));

    $this->assertNull(OriginalFile::open($path));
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
    $this->assertSame('This is a dummy file.', $root->textContent);
    $this->assertSame(['width', 'height', 'viewBox', 'font-family', 'font-size'], array_keys(iterator_to_array($root->attributes)));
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
    yield 'root between 2 comments' => ['<!-- <svg width="1" height="1"> --><svg width="3" height="4"/><!-- -->', '3', '4'];
    yield 'comment without an end' => ['<svg width="3" height="4"/><!-- ', '3', '4'];
    yield 'root in a comment' => ['<!-- <svg width="1" height="1"> --><svg width="3" height="4"/>', '3', '4'];
    yield 'sizes in another attribute' => ['<svg data-a="> width=\'1\' height=\'1\'" stroke-width="9" width="3" height="4"/>', '3', '4'];
    yield 'compressed' => ['<svg width="3" height="4"/>', '3', '4', TRUE];
    yield 'compressed, very long' => ['<svg width="3" height="4">' . str_repeat(' ', 4 * 1024 * 1024) . '</svg>', '3', '4', TRUE];
    yield 'damaged compression' => ["\x1F\x8B<svg width=\"3\" height=\"4\"/>", '100', '100'];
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
    yield 'csv' => ['a.csv', "\"This is a dummy file.\"\n"];
    yield 'json' => ['a.json', "{\"dummy\": \"This is a dummy file.\"}\n"];
    yield 'yaml' => ['a.yaml', "dummy: \"This is a dummy file.\"\n"];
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
    $this->assertSame('This is a dummy file.', trim($document->textContent));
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
    $this->assertSame('This is a dummy file.', trim((string) $document->body?->textContent));
  }

  #[DataProvider('dataProviderCustomText')]
  public function testCustomText(string $extension, string $text, string $expected): void {
    $this->assertSame($expected, $this->readText($extension, $this->generate('a.' . $extension, self::MARK, $text)));
  }

  public static function dataProviderCustomText(): \Iterator {
    $extensions = [
      'csv', 'html', 'json', 'rtf', 'txt', 'xml', 'yml', 'svg', 'svgz', 'gz', 'tar', 'tar.gz', 'zip',
      'docm', 'docx', 'dotx', 'odg', 'odp', 'ods', 'odt', 'potx', 'ppsx', 'pptm', 'pptx', 'xlsm', 'xlsx', 'xltx',
      'fodg', 'fodp', 'fods', 'fodt',
    ];

    foreach ($extensions as $extension) {
      yield $extension => [$extension, 'A dummy page.', 'A dummy page.'];
      // The text of a drawing is wrapped.
      yield $extension . ', special characters' => [$extension, self::SPECIAL_TEXT, str_starts_with($extension, 'svg') ? str_replace(' (y)', "\n(y)", self::SPECIAL_TEXT) : self::SPECIAL_TEXT];
    }

    // The standard fonts have only the characters of Windows-1252.
    yield 'pdf' => ['pdf', 'A dummy page.', 'A dummy page.'];
    yield 'pdf, special characters' => ['pdf', "(a) \\ <b>\nčé € Ж 😀", "(a) \\ <b>\n?é € ? ?"];
    yield 'escape sequence of Excel' => ['xlsx', 'a_x000A_b _x_', 'a_x005F_x000A_b _x_'];
    yield 'escape sequence of Excel in another type' => ['docx', 'a_x000A_b', 'a_x000A_b'];
    yield 'line breaks of other systems' => ['txt', "a\r\nb\rc", "a\nb\nc"];
    yield 'control characters' => ['xml', "a\0\x08\x0C\x1B\x7F\u{85}\u{FFFE}b\tc", "ab\tc"];
    yield 'only control characters' => ['docx', "\x01", ''];
    yield 'empty' => ['svg', '', ''];
  }

  #[DataProvider('dataProviderInvalidText')]
  public function testInvalidText(string $extension): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('The text of a dummy file must be valid UTF-8.');

    $this->generate('a.' . $extension, NULL, "a\xFF");
  }

  public static function dataProviderInvalidText(): \Iterator {
    yield 'type with a text' => ['txt'];
    yield 'type without a text' => ['mp3'];
  }

  #[DataProvider('dataProviderTypeWithoutText')]
  public function testTypeWithoutText(string $extension): void {
    $dummy = $this->generate('a.' . $extension, NULL, 'A dummy page.');

    $this->assertNotSame('', $dummy);
    $this->assertSame($this->generate('a.' . $extension, NULL), $dummy);
  }

  public static function dataProviderTypeWithoutText(): \Iterator {
    $extensions = [
      'doc', 'ppt', 'xls', '7z', 'bz2', 'rar', 'tar.bz2', 'tar.xz', 'xz',
      '3gp', 'aac', 'avi', 'flac', 'flv', 'm4a', 'mkv', 'mov', 'mp3', 'mp4', 'mpg', 'ogg', 'ogv', 'opus', 'wav', 'webm', 'wma', 'wmv',
    ];

    foreach ($extensions as $extension) {
      yield $extension => [$extension];
    }
  }

  public function testOpenDocumentHasNoThumbnail(): void {
    foreach (['odg', 'odp', 'ods', 'odt'] as $extension) {
      $zip = $this->openZip($this->generate('a.' . $extension, NULL));

      $this->assertSame('mimetype', $zip->getNameIndex(0));
      $entry = $zip->statIndex(0);
      $this->assertIsArray($entry);
      $this->assertSame(\ZipArchive::CM_STORE, $entry['comp_method']);
      $this->assertStringNotContainsString('Thumbnails', (string) $zip->getFromName('META-INF/manifest.xml'));
      $this->assertFalse($zip->getFromName('Thumbnails/thumbnail.png'));
    }
  }

  #[DataProvider('dataProviderLongPdfText')]
  public function testLongPdfText(int $words, int $expected_size, int $expected_lines): void {
    $dummy = $this->generate('a.pdf', NULL, trim(str_repeat('word ', $words)));

    $this->assertStringContainsString(sprintf('/F1 %d Tf', $expected_size), $dummy);
    $this->assertSame($expected_lines, substr_count($dummy, ' Tj'));
  }

  public static function dataProviderLongPdfText(): \Iterator {
    yield 'largest font' => [6, 24, 1];
    yield '2 lines' => [7, 24, 2];
    yield 'smaller font' => [200, 12, 17];
    yield 'smallest font' => [1000, 8, 56];
    yield 'cut off' => [5000, 8, 72];
  }

  #[DataProvider('dataProviderImageText')]
  #[Group('gd')]
  #[RequiresPhpExtension('gd')]
  public function testImageText(string $format, int $width, int $height, string $text, bool $is_drawn): void {
    $image = imagecreatefromstring($this->generate('a.' . $format, self::createImage($format === 'jpg' ? 'jpeg' : $format, $width, $height), $text));
    $this->assertInstanceOf(\GdImage::class, $image);
    $this->assertSame([$width, $height], [imagesx($image), imagesy($image)]);

    $dark = 0;

    for ($x = 0; $x < $width; $x++) {
      for ($y = 0; $y < $height; $y++) {
        $dark += (int) (imagecolorsforindex($image, (int) imagecolorat($image, $x, $y))['red'] < 128);
      }
    }

    $this->assertSame($is_drawn, $dark > 20);
  }

  public static function dataProviderImageText(): \Iterator {
    foreach (['png', 'jpg', 'gif', 'webp', 'avif'] as $format) {
      yield $format => [$format, 200, 50, 'A dummy page.', TRUE];
      yield $format . ', too small' => [$format, 20, 10, 'A dummy page.', FALSE];
    }

    yield 'wrapped' => ['png', 60, 60, 'A dummy page.', TRUE];
    yield 'too low' => ['png', 200, 12, 'A dummy page.', FALSE];
    yield 'word too long' => ['png', 60, 200, str_repeat('x', 40), FALSE];
    yield 'special characters' => ['png', 500, 60, self::SPECIAL_TEXT, TRUE];
    yield 'only characters that the font does not have' => ['png', 100, 50, 'Привет', TRUE];
    yield 'empty' => ['png', 100, 50, '', FALSE];
  }

  /**
   * Generate the dummy of an original file with the given content.
   */
  protected function generate(string $name, ?string $content, string $text = DummyText::DEFAULT): string {
    $path = self::$tmp . '/original/' . $name;

    if ($content !== NULL) {
      File::dump($path, $content);
    }

    return (new DummyGenerator())->generate($path, $text);
  }

  /**
   * Read the text of a dummy, with "\n" for each line break.
   */
  protected function readText(string $extension, string $dummy): string {
    return match ($extension) {
      'csv' => (string) str_getcsv(rtrim($dummy, "\n"), escape: '')[0],
      'gz' => substr((string) gzdecode($dummy), 0, -1),
      'html' => $this->readHtml($dummy),
      'json' => $this->readKey(json_decode($dummy, TRUE, flags: JSON_THROW_ON_ERROR)),
      'pdf' => $this->readPdf($dummy),
      'rtf' => $this->readRtf($dummy),
      'svgz' => $this->readXml((string) gzdecode($dummy)),
      'tar', 'tar.gz' => $this->readTar($extension, $dummy),
      'txt' => substr($dummy, 0, -1),
      'yml' => $this->readKey(Yaml::parse($dummy)),
      'zip' => substr((string) $this->openZip($dummy)->getFromName('dummy.txt'), 0, -1),
      'svg', 'xml', 'fodg', 'fodp', 'fods', 'fodt' => $this->readXml($dummy),
      default => $this->readXml((string) $this->openZip($dummy)->getFromName(match (substr($extension, 0, 2)) {
        'do' => 'word/document.xml',
        'od' => 'content.xml',
        'xl' => 'xl/sharedStrings.xml',
        default => 'ppt/slides/slide1.xml',
      })),
    };
  }

  protected function readKey(mixed $data): string {
    $this->assertIsArray($data);
    $this->assertSame(['dummy'], array_keys($data));
    $this->assertIsString($data['dummy']);

    return $data['dummy'];
  }

  protected function readHtml(string $html): string {
    $document = HTMLDocument::createFromString($html);

    foreach (iterator_to_array($document->querySelectorAll('br')) as $line_break) {
      $line_break->replaceWith("\n");
    }

    $this->assertNull($document->querySelector('b'));

    return trim((string) $document->body?->textContent);
  }

  protected function readXml(string $xml): string {
    $document = new \DOMDocument();
    $this->assertTrue($document->loadXML($xml));
    $lines = [''];

    foreach ((new \DOMXPath($document))->query('//text() | //*[local-name()="br" or local-name()="line-break"] | //*[local-name()="text" and @y > 20]') ?: [] as $node) {
      if ($node instanceof \DOMElement) {
        $lines[] = '';
      }
      elseif ($node instanceof \DOMText) {
        $lines[count($lines) - 1] .= $node->data;
      }
    }

    return trim(implode("\n", $lines));
  }

  protected function readPdf(string $pdf): string {
    $this->assertSame('xref', substr($pdf, (int) $this->match('/startxref\n(\d+)\n%%EOF\n$/D', $pdf), 4));
    preg_match_all('/^(\d{10}) 00000 n $/m', $pdf, $offsets);

    foreach ($offsets[1] as $index => $offset) {
      $this->assertStringStartsWith(($index + 1) . ' 0 obj', substr($pdf, (int) $offset, 10));
    }

    preg_match_all('/^\((.*)\) Tj T\*$/m', $pdf, $lines);

    return mb_convert_encoding(stripslashes(implode("\n", $lines[1])), 'UTF-8', 'Windows-1252');
  }

  protected function readRtf(string $rtf): string {
    $content = $this->match('/^\{\\\\rtf1.*\\\\fs24 (.*)\\\\par\}\n$/sD', $rtf);
    $this->assertMatchesRegularExpression('/^[\x20-\x7E]*$/D', $content);
    $text = preg_replace_callback('/(?:\\\\u-?\d+\?)+/', static function (array $escapes): string {
      preg_match_all('/-?\d+/', $escapes[0], $units);

      return mb_convert_encoding(pack('n*', ...array_map(intval(...), $units[0])), 'UTF-8', 'UTF-16BE');
    }, $content);

    return strtr((string) $text, ['\\line ' => "\n", '\\\\' => '\\', '\{' => '{', '\}' => '}']);
  }

  /**
   * Get the first group of a regular expression that has to match.
   */
  protected function match(string $pattern, string $subject): string {
    preg_match($pattern, $subject, $matches);
    $this->assertArrayHasKey(1, $matches);

    return $matches[1];
  }

  protected function readTar(string $extension, string $content): string {
    // PHP keeps the archives that it has read, by path.
    $archive = self::$tmp . '/read.' . $extension;
    File::dump($archive, $content);

    return substr(File::read('phar://' . $archive . '/dummy.txt'), 0, -1);
  }

  protected function openZip(string $content): \ZipArchive {
    $path = self::$tmp . '/dummy.zip';
    File::dump($path, $content);
    $zip = new \ZipArchive();
    $this->assertTrue($zip->open($path, \ZipArchive::CHECKCONS));

    return $zip;
  }

  /**
   * Create an original, or skip the test if this build of GD can't.
   */
  protected static function createImage(string $format, int $width, int $height): string {
    if (!function_exists('image' . $format)) {
      self::markTestSkipped(sprintf('GD cannot create "%s" images.', $format));
    }

    $image = imagecreatetruecolor(max(1, $width), max(1, $height));
    ob_start();
    match ($format) {
      'avif' => imageavif($image),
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
