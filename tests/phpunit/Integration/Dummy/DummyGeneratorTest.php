<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration\Dummy;

use AlexSkrypnyk\File\File;
use DrevOps\Sanitizer\Dummy\DummyGenerator;
use DrevOps\Sanitizer\Dummy\DummyText;
use DrevOps\Sanitizer\Dummy\OfficeDocument;
use DrevOps\Sanitizer\Dummy\PdfDocument;
use DrevOps\Sanitizer\Dummy\RasterImage;
use DrevOps\Sanitizer\Dummy\SvgImage;
use DrevOps\Sanitizer\Dummy\TarFile;
use DrevOps\Sanitizer\Dummy\TextFile;
use DrevOps\Sanitizer\Dummy\ZipFile;
use DrevOps\Sanitizer\Tests\Integration\IntegrationTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\ExecutableFinder;

/**
 * Integration test for the dummy files.
 *
 * Tests in the "parser" group open the dummies with other programs. They are
 * skipped if a program is not installed.
 */
#[CoversClass(DummyGenerator::class)]
#[CoversClass(DummyText::class)]
#[CoversClass(OfficeDocument::class)]
#[CoversClass(PdfDocument::class)]
#[CoversClass(RasterImage::class)]
#[CoversClass(SvgImage::class)]
#[CoversClass(TarFile::class)]
#[CoversClass(TextFile::class)]
#[CoversClass(ZipFile::class)]
#[Group('dummy')]
final class DummyGeneratorTest extends IntegrationTestCase {

  /**
   * A text with the special characters of every format.
   */
  protected const string SPECIAL_TEXT = "A <b>\"page\"</b> & \\par {x} (y)\nCafé Příliš";

  #[DataProvider('dataProviderImageInRestrictedProcess')]
  public function testImageInRestrictedProcess(string $setting, string $format, int $width, int $height): void {
    $header = 'IHDR' . pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0);
    $original = self::$tmp . '/original.' . $format;
    File::dump($original, "\x89PNG\r\n\x1A\n" . pack('N', 13) . $header . pack('N', crc32($header)));

    $code = 'require "vendor/autoload.php"; echo implode("x", array_slice(getimagesizefromstring((new DrevOps\Sanitizer\Dummy\DummyGenerator())->generate($argv[1])), 0, 2));';
    $this->processRun('php', ['-d', $setting, '-r', $code, $original]);

    $this->assertProcessSuccessful();
    $this->assertSame('100x100', $this->processGet()->getOutput());
    $this->assertSame('', $this->processGet()->getErrorOutput());
  }

  public static function dataProviderImageInRestrictedProcess(): \Iterator {
    foreach (['png', 'jpg', 'gif', 'webp', 'avif'] as $format) {
      yield $format . ' without GD' => ['disable_functions=imagecreate,imagecreatetruecolor', $format, 20, 10];
    }

    yield 'GD without WebP' => ['disable_functions=imagewebp', 'webp', 20, 10];
    yield 'GD without AVIF' => ['disable_functions=imageavif', 'avif', 20, 10];
    yield 'GD without true color' => ['disable_functions=imagecreatetruecolor', 'webp', 20, 10];
    yield 'GD without JPEG' => ['disable_functions=imagejpeg', 'jpg', 20, 10];
    yield 'low memory limit' => ['memory_limit=32M', 'png', 6000, 6000];
    yield 'rows rounded up to 2 memory pages' => ['memory_limit=64M', 'png', 4097, 12000];
  }

  #[DataProvider('dataProviderSvgSpeed')]
  public function testSvgSpeed(string $content): void {
    $original = self::$tmp . '/original.svg';
    File::dump($original, $content);

    // PHP can have no compiler for expressions, which makes them much slower.
    $code = 'require "vendor/autoload.php"; $start = hrtime(TRUE); (new DrevOps\Sanitizer\Dummy\SvgImage())->measure($argv[1]); echo (hrtime(TRUE) - $start) / 1e9;';
    $this->processRun('php', ['-d', 'pcre.jit=0', '-r', $code, $original]);

    $this->assertProcessSuccessful();
    $this->assertLessThan(0.5, (float) $this->processGet()->getOutput());
  }

  public static function dataProviderSvgSpeed(): \Iterator {
    yield 'long name' => ['<svg ' . str_repeat('a', 65000) . ' !="">'];
    yield 'comments without an end' => [str_repeat('<!--', 16000) . '->'];
  }

  #[DataProvider('dataProviderMedia')]
  #[Group('parser')]
  public function testMedia(string $extension, string $expected_format, string $expected_type): void {
    $path = $this->dumpDummy($extension);

    $this->runTool('ffprobe', ['-v', 'error', '-show_entries', 'format=format_name:stream=codec_type', '-of', 'default=nokey=1:noprint_wrappers=1', $path]);
    [$type, $format] = explode("\n", $this->processGet()->getOutput());
    $this->assertSame($expected_type, $type);
    $this->assertStringContainsString($expected_format, $format);

    // Decode every frame.
    $this->runTool('ffmpeg', ['-nostdin', '-v', 'error', '-xerror', '-i', $path, '-f', 'null', '-']);
    $this->assertSame('', $this->processGet()->getErrorOutput());
  }

  public static function dataProviderMedia(): \Iterator {
    yield 'mp3' => ['mp3', 'mp3', 'audio'];
    yield 'wav' => ['wav', 'wav', 'audio'];
    yield 'ogg' => ['ogg', 'ogg', 'audio'];
    yield 'opus' => ['opus', 'ogg', 'audio'];
    yield 'flac' => ['flac', 'flac', 'audio'];
    yield 'm4a' => ['m4a', 'm4a', 'audio'];
    yield 'aac' => ['aac', 'aac', 'audio'];
    yield 'wma' => ['wma', 'asf', 'audio'];
    yield 'mp4' => ['mp4', 'mp4', 'video'];
    yield 'mov' => ['mov', 'mov', 'video'];
    yield 'mkv' => ['mkv', 'matroska', 'video'];
    yield 'flv' => ['flv', 'flv', 'video'];
    yield '3gp' => ['3gp', '3gp', 'video'];
    yield 'avi' => ['avi', 'avi', 'video'];
    yield 'wmv' => ['wmv', 'asf', 'video'];
    yield 'webm' => ['webm', 'webm', 'video'];
    yield 'ogv' => ['ogv', 'ogg', 'video'];
    yield 'mpg' => ['mpg', 'mpeg', 'video'];
    yield 'small png' => ['png', 'png', 'video'];
    yield 'small jpg' => ['jpg', 'jp', 'video'];
    yield 'small gif' => ['gif', 'gif', 'video'];
    yield 'small webp' => ['webp', 'webp', 'video'];
    yield 'small avif' => ['avif', 'mov', 'video'];
  }

  #[DataProvider('dataProviderArchive')]
  #[Group('parser')]
  public function testArchive(string $extension, string $text = DummyText::DEFAULT): void {
    $path = $this->dumpDummy($extension, text: $text);

    $this->runTool('bsdtar', ['-xOf', $path, 'dummy.txt']);

    $this->assertSame($text . "\n", $this->processGet()->getOutput());
  }

  public static function dataProviderArchive(): \Iterator {
    foreach (['zip', 'tar', 'tar.gz', 'tar.bz2', 'tar.xz', '7z', 'rar'] as $extension) {
      yield $extension => [$extension];
    }

    foreach (['zip', 'tar', 'tar.gz'] as $extension) {
      yield $extension . ' with a text' => [$extension, self::SPECIAL_TEXT];
    }
  }

  #[DataProvider('dataProviderCompressed')]
  #[Group('parser')]
  public function testCompressed(string $extension, string $command): void {
    $path = $this->dumpDummy($extension);

    $this->runTool($command, ['-dc', $path]);

    $this->assertSame("This is a dummy file.\n", $this->processGet()->getOutput());
  }

  public static function dataProviderCompressed(): \Iterator {
    yield 'gz' => ['gz', 'gzip'];
    yield 'bz2' => ['bz2', 'bzip2'];
    yield 'xz' => ['xz', 'xz'];
  }

  #[Group('parser')]
  public function testPdf(): void {
    $this->assertPdfHasText($this->dumpDummy('pdf'), 'This is a dummy file.');
    // The standard fonts do not have the letter "ř".
    $this->assertPdfHasText($this->dumpDummy('pdf', text: self::SPECIAL_TEXT), 'A <b>"page"</b> & \par {x} (y) Café P?íliš');
  }

  #[DataProvider('dataProviderDocuments')]
  #[Group('parser')]
  public function testDocuments(string $text, array $fixed_extensions): void {
    $extensions = [
      ...$fixed_extensions,
      'docm', 'docx', 'dotx', 'fodt', 'odt', 'rtf',
      'fods', 'ods', 'xlsm', 'xlsx', 'xltx',
      'fodp', 'odp', 'potx', 'ppsx', 'pptm', 'pptx',
      'fodg', 'odg',
    ];
    // The converted file keeps only the base name of its source.
    $paths = array_map(fn(string $extension): string => $this->dumpDummy($extension, $extension, $text), $extensions);

    // 1 run converts every document, because starting LibreOffice is slow.
    $this->runTool('soffice', ['-env:UserInstallation=file://' . self::$tmp . '/profile', '--headless', '--convert-to', 'pdf', '--outdir', self::$tmp . '/pdf', ...$paths], 240);

    foreach ($extensions as $extension) {
      $this->assertPdfHasText(self::$tmp . '/pdf/' . $extension . '.pdf', $text);
    }
  }

  public static function dataProviderDocuments(): \Iterator {
    yield 'default text' => [DummyText::DEFAULT, ['doc', 'ppt', 'xls']];
    yield 'special characters' => [self::SPECIAL_TEXT, []];
  }

  /**
   * Assert that a PDF has 1 page with a text, whatever its line breaks are.
   */
  protected function assertPdfHasText(string $path, string $text): void {
    $this->runTool('pdfinfo', [$path]);
    $this->assertMatchesRegularExpression('/^Pages:\s+1$/m', $this->processGet()->getOutput(), $path);
    $this->assertSame('', $this->processGet()->getErrorOutput(), $path);

    $this->runTool('pdftotext', [$path, '-']);
    $this->assertStringContainsString((string) preg_replace('/\s+/', '', $text), (string) preg_replace('/\s+/', '', $this->processGet()->getOutput()), $path);
  }

  /**
   * Write the dummy of a missing original, and return its path.
   */
  protected function dumpDummy(string $extension, string $name = 'dummy', string $text = DummyText::DEFAULT): string {
    $path = self::$tmp . '/' . $name . '.' . $extension;
    File::dump($path, (new DummyGenerator())->generate('missing.' . $extension, $text));

    return $path;
  }

  /**
   * Run a program successfully, or skip the test if it is not installed.
   */
  protected function runTool(string $command, array $arguments, int $timeout = 60): void {
    if ((new ExecutableFinder())->find($command) === NULL) {
      $this->markTestSkipped(sprintf('The "%s" command is not installed.', $command));
    }

    $this->processRun($command, $arguments, timeout: $timeout, idle_timeout: $timeout);
    $this->assertProcessSuccessful();
  }

}
