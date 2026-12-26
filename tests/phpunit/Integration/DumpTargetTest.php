<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration;

use AlexSkrypnyk\File\File;
use DrevOps\Sanitizer\Database\DumpStream;
use DrevOps\Sanitizer\Database\DumpTarget;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Integration test for writing a dump to a file.
 */
#[CoversClass(DumpTarget::class)]
#[CoversClass(DumpStream::class)]
final class DumpTargetTest extends IntegrationTestCase {

  /**
   * The directory of the dump file.
   */
  protected string $directory;

  protected function setUp(): void {
    parent::setUp();

    $this->directory = self::$sut . '/dumps';
    File::mkdir($this->directory);

    set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
      throw new \ErrorException($message, 0, $severity, $file, $line);
    });
  }

  protected function tearDown(): void {
    restore_error_handler();

    parent::tearDown();
  }

  #[DataProvider('dataProviderCommit')]
  public function testCommit(string $compression, string $reader): void {
    $file = $this->directory . '/dump.sql';
    $content = str_repeat("INSERT INTO log VALUES (1);\n", 20000);
    $umask = umask(0);
    $target = new DumpTarget($file);

    try {
      $stream = $this->openStream($target, $compression);
      $files = $this->listDirectory();
      $this->assertCount(1, $files);
      $this->assertMatchesRegularExpression('/^\.sanitizer-[0-9a-f]{16}\.tmp$/', $files[0]);
      $this->assertSame(0600, fileperms($this->directory . '/' . $files[0]) & 0777);
      $this->assertSame(0, umask());

      $this->assertSame(strlen($content), fwrite($stream, $content));
      fclose($stream);
      $this->assertFileDoesNotExist($file);
      $target->commit();
    }
    finally {
      $target->close();
      umask($umask);
    }

    $this->assertSame(['dump.sql'], $this->listDirectory());
    $this->assertSame(0600, fileperms($file) & 0777);
    $this->assertSame($content, file_get_contents($reader . $file));
    $this->assertNotContains('sanitizer-dump', stream_get_wrappers());
  }

  public static function dataProviderCommit(): \Iterator {
    yield 'no compression' => ['none', ''];
    yield 'gzip' => ['gzip', 'compress.zlib://'];
    yield 'bzip2' => ['bzip2', 'compress.bzip2://'];
  }

  #[DataProvider('dataProviderCloseWithoutCommit')]
  public function testCloseWithoutCommit(string $compression): void {
    $file = $this->directory . '/dump.sql';
    File::dump($file, 'existing');

    $target = new DumpTarget($file);
    $stream = $this->openStream($target, $compression);
    fwrite($stream, 'partial');
    fclose($stream);
    $target->close();
    $target->close();

    $this->assertSame(['dump.sql'], $this->listDirectory());
    $this->assertSame('existing', File::read($file));
  }

  public static function dataProviderCloseWithoutCommit(): \Iterator {
    yield 'no compression' => ['none'];
    yield 'gzip' => ['gzip'];
    yield 'bzip2' => ['bzip2'];
  }

  public function testReplace(): void {
    $file = $this->directory . '/dump.sql';
    File::dump($file, 'existing');

    $this->writeDump($file);

    $this->assertSame('dump', File::read($file));
    $this->assertSame(['dump.sql'], $this->listDirectory());
  }

  public function testMissingShell(): void {
    $path = (string) getenv('PATH');
    putenv('PATH=' . $this->directory);

    try {
      $this->writeDump($this->directory . '/dump.sql');
    }
    finally {
      putenv('PATH=' . $path);
    }

    $this->assertSame('dump', File::read($this->directory . '/dump.sql'));
    $this->assertSame(['dump.sql'], $this->listDirectory());
  }

  public function testLink(): void {
    File::mkdir(self::$sut . '/other');
    File::dump(self::$sut . '/other/real.sql', 'existing');
    symlink(self::$sut . '/other/real.sql', $this->directory . '/dump.sql');

    $this->writeDump($this->directory . '/dump.sql');

    $this->assertTrue(is_link($this->directory . '/dump.sql'));
    $this->assertFalse(is_link(self::$sut . '/other/real.sql'));
    $this->assertSame('dump', File::read(self::$sut . '/other/real.sql'));
  }

  public function testDevice(): void {
    $this->writeDump('/dev/null');

    $this->assertSame('char', filetype('/dev/null'));
  }

  #[DataProvider('dataProviderOpenFailure')]
  public function testOpenFailure(string $path, string $expected_error): void {
    File::mkdir($this->directory . '/directory');
    symlink($this->directory . '/missing.sql', $this->directory . '/link.sql');
    $files = $this->listDirectory();
    $target = new DumpTarget($this->directory . '/' . $path);

    try {
      $target->open();
      $this->fail('The target was opened.');
    }
    catch (\RuntimeException $exception) {
      $this->assertSame(sprintf($expected_error, $this->directory . '/' . $path), $exception->getMessage());
    }
    finally {
      $target->close();
    }

    $this->assertSame($files, $this->listDirectory());
  }

  public static function dataProviderOpenFailure(): \Iterator {
    yield 'missing directory' => ['missing/dump.sql', 'Cannot write "%s": No such file or directory.'];
    yield 'directory' => ['directory', 'Cannot write "%s": Is a directory.'];
    yield 'link to a missing file' => ['link.sql', 'Cannot write "%s", because it is a link to a missing file.'];
  }

  public function testCommitWithoutOpen(): void {
    $this->expectException(\LogicException::class);
    $this->expectExceptionMessage('The dump target is not open.');

    (new DumpTarget($this->directory . '/dump.sql'))->commit();
  }

  public function testIncompleteWrite(): void {
    [$reader, $writer] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, 0) ?: [NULL, NULL];
    $this->assertIsResource($reader);
    $this->assertIsResource($writer);
    stream_set_blocking($writer, FALSE);
    $url = DumpStream::add('dump', $writer);

    try {
      $stream = fopen($url, 'wb');
      $this->assertIsResource($stream);
      $this->expectException(\RuntimeException::class);
      fwrite($stream, str_repeat('a', 10_000_000));
    }
    finally {
      DumpStream::removeAll();
    }
  }

  /**
   * Write a complete dump.
   */
  protected function writeDump(string $path): void {
    $target = new DumpTarget($path);

    try {
      $stream = $this->openStream($target);
      fwrite($stream, 'dump');
      fclose($stream);
      $target->commit();
    }
    finally {
      $target->close();
    }
  }

  /**
   * Open a target the way that the dump library does.
   *
   * @return resource
   *   The stream.
   */
  protected function openStream(DumpTarget $target, string $compression = 'none'): mixed {
    $stream = fopen($target->open($compression), 'wb');
    $this->assertIsResource($stream);

    return $stream;
  }

  /**
   * List the names in the directory of the dump, hidden ones included.
   *
   * @return list<string>
   *   The names.
   */
  protected function listDirectory(): array {
    return array_values(array_diff(scandir($this->directory) ?: [], ['.', '..']));
  }

}
