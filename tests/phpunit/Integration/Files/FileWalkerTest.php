<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration\Files;

use AlexSkrypnyk\File\File;
use DrevOps\Sanitizer\Files\FilesException;
use DrevOps\Sanitizer\Files\FileWalker;
use DrevOps\Sanitizer\Tests\Integration\IntegrationTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Integration test for the walk through a files directory.
 */
#[CoversClass(FileWalker::class)]
#[Group('files')]
final class FileWalkerTest extends IntegrationTestCase {

  /**
   * The directory to walk.
   */
  protected string $source;

  protected function setUp(): void {
    parent::setUp();

    $this->source = self::$sut . '/files';
    File::mkdir($this->source);
  }

  protected function tearDown(): void {
    if (is_dir($this->source . '/locked')) {
      chmod($this->source . '/locked', 0755);
    }

    parent::tearDown();
  }

  #[DataProvider('dataProviderWalk')]
  public function testWalk(string $suffix): void {
    $names = ['.htaccess', '0', 'a.txt', "line\nbreak.txt", 'private/2024/b.txt', 'private/c.txt'];

    foreach ($names as $name) {
      File::dump($this->source . '/' . $name, $name);
    }

    File::mkdir($this->source . '/empty');

    $walker = new FileWalker($this->source . $suffix);

    // A second walk gives the same result.
    foreach ([1, 2] as $ignored) {
      $this->assertSame($names, $this->getPaths($walker));
      $this->assertSame(0, $walker->getLinksCount());
      $this->assertSame(0, $walker->getSpecialsCount());
    }
  }

  public static function dataProviderWalk(): \Iterator {
    yield 'path' => [''];
    yield 'path with a slash at the end' => ['/'];
  }

  public function testLinks(): void {
    File::dump($this->source . '/a.txt', 'a');
    File::dump(self::$sut . '/outside/secret.txt', 'secret');
    symlink(self::$sut . '/outside', $this->source . '/directory');
    symlink(self::$sut . '/outside/secret.txt', $this->source . '/file.txt');
    symlink($this->source, $this->source . '/loop');
    symlink('missing', $this->source . '/broken');

    $walker = new FileWalker($this->source);

    foreach ([1, 2] as $ignored) {
      $this->assertSame(['a.txt'], $this->getPaths($walker));
      $this->assertSame(4, $walker->getLinksCount());
    }
  }

  public function testSourceIsLink(): void {
    File::dump($this->source . '/a.txt', 'a');
    symlink($this->source, self::$sut . '/link');

    $walker = new FileWalker(self::$sut . '/link');

    $this->assertSame(['a.txt'], $this->getPaths($walker));
    $this->assertSame(0, $walker->getLinksCount());
  }

  public function testSpecials(): void {
    File::dump($this->source . '/a.txt', 'a');
    // The path of a socket has a maximum length of about 100 bytes.
    $cwd = File::cwd();
    chdir($this->source);
    $socket = stream_socket_server('unix://socket');
    chdir($cwd);
    $this->assertIsResource($socket);

    $walker = new FileWalker($this->source);

    $this->assertSame(['a.txt'], $this->getPaths($walker));
    $this->assertSame(1, $walker->getSpecialsCount());
    $this->assertSame(0, $walker->getLinksCount());

    fclose($socket);
  }

  public function testDeletedFile(): void {
    File::dump($this->source . '/a.txt', 'a');
    File::dump($this->source . '/b.txt', 'b');
    $walker = new FileWalker($this->source);
    $paths = [];

    foreach ($walker->walk() as $path) {
      $paths[] = $path;
      File::remove([$this->source . '/a.txt', $this->source . '/b.txt']);
    }

    $this->assertCount(1, $paths);
    $this->assertSame(0, $walker->getLinksCount() + $walker->getSpecialsCount());
  }

  public function testMemory(): void {
    for ($i = 0; $i < 5000; $i++) {
      touch($this->source . '/' . str_repeat('a', 200) . $i);
    }

    $count = 0;
    $memory = memory_get_usage();
    memory_reset_peak_usage();

    foreach ((new FileWalker($this->source))->walk() as $ignored) {
      $count++;
    }

    $this->assertSame(5000, $count);
    // The names alone take more than 1 MB.
    $this->assertLessThan(256 * 1024, memory_get_peak_usage() - $memory);
  }

  #[DataProvider('dataProviderLockedDirectory')]
  public function testLockedDirectory(int $permissions): void {
    if (posix_geteuid() === 0) {
      $this->markTestSkipped('The root user can read every directory.');
    }

    File::dump($this->source . '/locked/a.txt', 'a');
    chmod($this->source . '/locked', $permissions);

    $this->expectException(FilesException::class);
    $this->expectExceptionMessage(sprintf('The directory "%s/locked" cannot be read.', $this->source));

    $this->getPaths(new FileWalker($this->source));
  }

  public static function dataProviderLockedDirectory(): \Iterator {
    yield 'no permissions' => [0000];
    yield 'names only' => [0444];
    yield 'files only' => [0111];
  }

  public function testLockedDirectoryNameIsEscaped(): void {
    if (posix_geteuid() === 0) {
      $this->markTestSkipped('The root user can read every directory.');
    }

    File::mkdir($this->source . '/locked');
    $directory = $this->source . "/locked/a\e[2J\nb";
    mkdir($directory, 0000);

    try {
      $this->getPaths(new FileWalker($this->source));
      $this->fail('An exception was expected.');
    }
    catch (FilesException $exception) {
      $this->assertStringEndsWith('/locked/a\x1B[2J\x0Ab" cannot be read.', $exception->getMessage());
    }
    finally {
      chmod($directory, 0755);
    }
  }

  #[DataProvider('dataProviderWrongSource')]
  public function testWrongSource(string $source): void {
    File::dump(self::$sut . '/file', 'a');

    $this->expectException(FilesException::class);
    $this->expectExceptionMessage('is not a directory or cannot be read.');

    $this->getPaths(new FileWalker($source === '' ? '' : self::$sut . '/' . $source));
  }

  public static function dataProviderWrongSource(): \Iterator {
    yield 'empty' => [''];
    yield 'missing' => ['missing'];
    yield 'file' => ['file'];
  }

  /**
   * Get the sorted paths of all files.
   */
  protected function getPaths(FileWalker $walker): array {
    $paths = iterator_to_array($walker->walk(), FALSE);
    sort($paths, SORT_STRING);

    return $paths;
  }

}
