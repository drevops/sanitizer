<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration\Dummy;

use AlexSkrypnyk\File\File;
use DrevOps\Sanitizer\Dummy\DummyGenerator;
use DrevOps\Sanitizer\Dummy\RasterImage;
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
#[CoversClass(RasterImage::class)]
#[Group('dummy')]
final class DummyGeneratorTest extends IntegrationTestCase {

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
    foreach (['png', 'jpg', 'gif', 'webp'] as $format) {
      yield $format . ' without GD' => ['disable_functions=imagecreate,imagecreatetruecolor', $format, 20, 10];
    }

    yield 'GD without WebP' => ['disable_functions=imagewebp', 'webp', 20, 10];
    yield 'GD without true color' => ['disable_functions=imagecreatetruecolor', 'webp', 20, 10];
    yield 'GD without JPEG' => ['disable_functions=imagejpeg', 'jpg', 20, 10];
    yield 'low memory limit' => ['memory_limit=32M', 'png', 6000, 6000];
    yield 'rows rounded up to 2 memory pages' => ['memory_limit=64M', 'png', 4097, 12000];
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
  }

  #[DataProvider('dataProviderArchive')]
  #[Group('parser')]
  public function testArchive(string $extension): void {
    $path = $this->dumpDummy($extension);

    $this->runTool('bsdtar', ['-xOf', $path, 'dummy.txt']);

    $this->assertSame("This is a dummy file.\n", $this->processGet()->getOutput());
  }

  public static function dataProviderArchive(): \Iterator {
    foreach (['zip', 'tar', 'tar.gz', 'tar.bz2', 'tar.xz', '7z', 'rar'] as $extension) {
      yield $extension => [$extension];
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
    $this->assertPdfIsDummy($this->dumpDummy('pdf'));
  }

  #[Group('parser')]
  public function testDocuments(): void {
    $extensions = [
      'doc', 'docm', 'docx', 'dotx', 'fodt', 'odt', 'rtf',
      'fods', 'ods', 'xls', 'xlsm', 'xlsx', 'xltx',
      'fodp', 'odp', 'potx', 'ppsx', 'ppt', 'pptm', 'pptx',
      'fodg', 'odg',
    ];
    // The converted file keeps only the base name of its source.
    $paths = array_map(fn(string $extension): string => $this->dumpDummy($extension, $extension), $extensions);

    // 1 run converts every document, because starting LibreOffice is slow.
    $this->runTool('soffice', ['-env:UserInstallation=file://' . self::$tmp . '/profile', '--headless', '--convert-to', 'pdf', '--outdir', self::$tmp . '/pdf', ...$paths], 240);

    foreach ($extensions as $extension) {
      $this->assertPdfIsDummy(self::$tmp . '/pdf/' . $extension . '.pdf');
    }
  }

  /**
   * Assert that a PDF has 1 page that says it is a dummy.
   */
  protected function assertPdfIsDummy(string $path): void {
    $this->runTool('pdfinfo', [$path]);
    $this->assertMatchesRegularExpression('/^Pages:\s+1$/m', $this->processGet()->getOutput(), $path);
    $this->assertSame('', $this->processGet()->getErrorOutput(), $path);

    $this->runTool('pdftotext', [$path, '-']);
    $this->assertStringContainsString('This is a dummy file.', $this->processGet()->getOutput(), $path);
  }

  /**
   * Write the dummy of a missing original, and return its path.
   */
  protected function dumpDummy(string $extension, string $name = 'dummy'): string {
    $path = self::$tmp . '/' . $name . '.' . $extension;
    File::dump($path, (new DummyGenerator())->generate('missing.' . $extension));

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
