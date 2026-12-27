<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration;

use AlexSkrypnyk\File\File;
use DrevOps\Sanitizer\Database\DumpTarget;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;

/**
 * Integration test for writing a dump to a file.
 */
#[CoversClass(DumpTarget::class)]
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

  public function testCommit(): void {
    $file = $this->directory . '/dump.sql';
    $content = str_repeat("INSERT INTO log VALUES (1);\n", 20000);
    $umask = umask(0);
    $target = new DumpTarget($file);

    try {
      $stream = $target->open();
      $files = $this->listDirectory();
      $this->assertCount(1, $files);
      $this->assertMatchesRegularExpression('/^\.sanitizer-[0-9a-f]{16}\.tmp$/', $files[0]);
      $this->assertSame(0600, fileperms($this->directory . '/' . $files[0]) & 0777);
      $this->assertSame(0, umask());

      $this->assertSame(strlen($content), fwrite($stream, $content));
      $this->assertFileDoesNotExist($file);
      $target->commit();
    }
    finally {
      $target->close();
      umask($umask);
    }

    $this->assertSame(['dump.sql'], $this->listDirectory());
    $this->assertSame(0600, fileperms($file) & 0777);
    $this->assertSame($content, File::read($file));
  }

  public function testPermissionsWithoutUmask(): void {
    $file = $this->directory . '/dump.sql';
    $target = new class($file) extends DumpTarget {

      /**
       * {@inheritdoc}
       */
      #[\Override]
      protected function openFile(string $path, string $mode): mixed {
        $file = parent::openFile($path, $mode);
        // A default ACL of the directory has the same effect.
        chmod($path, 0664);

        return $file;
      }

    };

    try {
      fwrite($target->open(), 'dump');
      $this->assertSame(0600, fileperms($this->directory . '/' . $this->listDirectory()[0]) & 0777);
      $target->commit();
    }
    finally {
      $target->close();
    }

    clearstatcache();
    $this->assertSame(0600, fileperms($file) & 0777);
  }

  public function testFileIsCreatedAfterCleanupIsReady(): void {
    $path = (string) getenv('PATH');
    $calls = self::$sut . '/bin/calls.log';
    File::dump(self::$sut . '/bin/sh', "#!/bin/sh\nsleep 0.3\nls -A '" . $this->directory . "' > '" . $calls . "'\nexec /bin/sh \"\$@\"\n");
    chmod(self::$sut . '/bin/sh', 0755);
    putenv('PATH=' . self::$sut . '/bin:' . $path);
    $target = new DumpTarget($this->directory . '/dump.sql');

    try {
      $target->open();
      // The slow shell has started, and it found no file.
      $this->assertFileExists($calls);
      $this->assertSame('', File::read($calls));
      $this->assertCount(1, $this->listDirectory());
    }
    finally {
      $target->close();
      putenv('PATH=' . $path);
    }
  }

  public function testCloseWithoutCommit(): void {
    $file = $this->directory . '/dump.sql';
    File::dump($file, 'existing');

    $target = new DumpTarget($file);
    $stream = $target->open();
    fwrite($stream, 'partial');
    $target->close();
    $target->close();

    $this->assertSame(['dump.sql'], $this->listDirectory());
    $this->assertSame('existing', File::read($file));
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

  #[DataProvider('dataProviderOtherOwner')]
  public function testOtherOwner(string $type, int $permissions, bool $is_refused): void {
    $file = $this->directory . '/dump.sql';
    File::dump(self::$sut . '/real.sql', 'existing');

    if ($type === 'pipe') {
      (new Process(['mkfifo', $file]))->mustRun();
    }
    else {
      symlink(self::$sut . '/' . ($type === 'link' ? 'real.sql' : 'missing.sql'), $file);
    }

    chmod($this->directory, $permissions);
    $target = new class($file) extends DumpTarget {

      /**
       * {@inheritdoc}
       */
      #[\Override]
      protected function getTrustedUsers(string $directory): array {
        return [-1];
      }

    };

    if ($is_refused) {
      $this->expectException(\RuntimeException::class);
      $this->expectExceptionMessage(sprintf('Cannot write "%s", because it is a link or a pipe of another user.', $file));
    }

    try {
      fwrite($target->open(), 'dump');
      $target->commit();
    }
    finally {
      $target->close();
      $this->assertSame($is_refused ? 'existing' : 'dump', File::read(self::$sut . '/real.sql'));
    }
  }

  public static function dataProviderOtherOwner(): \Iterator {
    yield 'pipe' => ['pipe', 0777, TRUE];
    yield 'link' => ['link', 0777, TRUE];
    yield 'link, directory of a group' => ['link', 0775, TRUE];
    yield 'link to a missing file' => ['missing', 0777, TRUE];
    yield 'link in a directory that others cannot write to' => ['link', 0755, FALSE];
  }

  public function testOwnLinkInSharedDirectory(): void {
    File::dump(self::$sut . '/real.sql', 'existing');
    symlink(self::$sut . '/real.sql', $this->directory . '/dump.sql');
    chmod($this->directory, 0777);

    $this->writeDump($this->directory . '/dump.sql');

    $this->assertSame('dump', File::read(self::$sut . '/real.sql'));
  }

  #[DataProvider('dataProviderOtherLinkOnTheWay')]
  public function testOtherLinkOnTheWay(int $permissions, bool $is_refused): void {
    $file = self::$sut . '/dump.sql';
    File::dump(self::$sut . '/real.sql', 'existing');
    symlink('../real.sql', $this->directory . '/other.sql');
    symlink('dumps/other.sql', $file);
    chmod($this->directory, $permissions);
    $target = new class($file, $this->directory) extends DumpTarget {

      public function __construct(string $path, protected string $otherDirectory) {
        parent::__construct($path);
      }

      /**
       * {@inheritdoc}
       */
      #[\Override]
      protected function getTrustedUsers(string $directory): array {
        return realpath($directory) === realpath($this->otherDirectory) ? [-1] : parent::getTrustedUsers($directory);
      }

    };

    if ($is_refused) {
      $this->expectException(\RuntimeException::class);
      $this->expectExceptionMessage(sprintf('Cannot write "%s", because it is a link or a pipe of another user.', $file));
    }

    try {
      fwrite($target->open(), 'dump');
      $target->commit();
    }
    finally {
      $target->close();
      $this->assertSame($is_refused ? 'existing' : 'dump', File::read(self::$sut . '/real.sql'));
      $this->assertTrue(is_link($file));
      $this->assertSame(['other.sql'], $this->listDirectory());
    }
  }

  public static function dataProviderOtherLinkOnTheWay(): \Iterator {
    yield 'shared directory' => [0777, TRUE];
    yield 'directory that others cannot write to' => [0755, FALSE];
  }

  #[DataProvider('dataProviderLinkChain')]
  public function testLinkChain(int $links, bool $is_refused): void {
    File::dump($this->directory . '/link0.sql', 'existing');

    for ($number = 1; $number <= $links; $number++) {
      symlink(sprintf('link%s.sql', $number - 1), sprintf('%s/link%s.sql', $this->directory, $number));
    }

    $file = sprintf('%s/link%s.sql', $this->directory, $links);

    if ($is_refused) {
      $this->expectException(\RuntimeException::class);
      $this->expectExceptionMessage(sprintf('Cannot write "%s", because it leads through more than 40 links.', $file));
    }

    try {
      $this->writeDump($file);
    }
    finally {
      $this->assertSame($is_refused ? 'existing' : 'dump', File::read($this->directory . '/link0.sql'));
      $this->assertTrue(is_link($this->directory . '/link1.sql'));
    }
  }

  public static function dataProviderLinkChain(): \Iterator {
    yield 'highest number' => [40, FALSE];
    yield 'too many' => [41, TRUE];
  }

  public function testReplacedBeforeOpen(): void {
    $file = $this->directory . '/dump.sql';
    (new Process(['mkfifo', $file]))->mustRun();
    $target = new class($file) extends DumpTarget {

      /**
       * {@inheritdoc}
       */
      #[\Override]
      protected function openFile(string $path, string $mode): mixed {
        unlink($path);
        File::dump($path, 'existing');

        return parent::openFile($path, $mode);
      }

    };

    $this->expectException(\RuntimeException::class);
    $this->expectExceptionMessage(sprintf('Cannot write "%s", because it was replaced during the run.', $file));

    try {
      $target->open();
    }
    finally {
      $target->close();
      $this->assertSame('existing', File::read($file));
    }
  }

  public function testDevice(): void {
    $this->writeDump('/dev/null');

    $this->assertSame('char', filetype('/dev/null'));
  }

  #[DataProvider('dataProviderOpenFailure')]
  public function testOpenFailure(string $path, string $expected_error): void {
    File::mkdir($this->directory . '/directory');
    symlink($this->directory . '/missing.sql', $this->directory . '/link.sql');
    symlink('loop.sql', $this->directory . '/loop.sql');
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
    yield 'link to itself' => ['loop.sql', 'Cannot write "%s", because it leads through more than 40 links.'];
  }

  public function testCommitWithoutOpen(): void {
    $this->expectException(\LogicException::class);
    $this->expectExceptionMessage('The dump target is not open.');

    (new DumpTarget($this->directory . '/dump.sql'))->commit();
  }

  /**
   * Write a complete dump.
   */
  protected function writeDump(string $path): void {
    $target = new DumpTarget($path);

    try {
      $stream = $target->open();
      fwrite($stream, 'dump');
      $target->commit();
    }
    finally {
      $target->close();
    }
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
