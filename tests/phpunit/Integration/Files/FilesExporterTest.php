<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration\Files;

use AlexSkrypnyk\File\File;
use DrevOps\Sanitizer\Config\ConfigException;
use DrevOps\Sanitizer\Config\Profile;
use DrevOps\Sanitizer\Config\ProfileLoader;
use DrevOps\Sanitizer\Dummy\DummyCache;
use DrevOps\Sanitizer\Dummy\DummyGenerator;
use DrevOps\Sanitizer\Dummy\DummyText;
use DrevOps\Sanitizer\Dummy\TextFile;
use DrevOps\Sanitizer\Files\FileCallTrait;
use DrevOps\Sanitizer\Files\FilesException;
use DrevOps\Sanitizer\Files\FilesExporter;
use DrevOps\Sanitizer\Files\FilesMap;
use DrevOps\Sanitizer\Files\FilesTarget;
use DrevOps\Sanitizer\Files\FileWalker;
use DrevOps\Sanitizer\Files\OpenFileTrait;
use DrevOps\Sanitizer\Files\TarTarget;
use DrevOps\Sanitizer\Process\CleanupProcess;
use DrevOps\Sanitizer\Tar\TarHeader;
use DrevOps\Sanitizer\Tests\Integration\IntegrationTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Process\Process;

/**
 * Integration test for copies of a source that changes during the run.
 */
#[CoversClass(FilesExporter::class)]
#[CoversClass(FilesTarget::class)]
#[CoversClass(TarHeader::class)]
#[CoversClass(TarTarget::class)]
#[CoversTrait(FileCallTrait::class)]
#[CoversTrait(OpenFileTrait::class)]
#[Group('files')]
final class FilesExporterTest extends IntegrationTestCase {

  /**
   * The directory to copy.
   */
  protected string $source;

  /**
   * The directory to write to.
   */
  protected string $target;

  protected function setUp(): void {
    parent::setUp();

    $this->source = self::$sut . '/files';
    $this->target = self::$sut . '/copy';
    File::dump($this->source . '/directory/a.txt', 'a');
    File::dump(self::$sut . '/outside/a.txt', 'real-secret');
  }

  #[DataProvider('dataProviderChangedSource')]
  public function testChangedSource(string $action, string $change): void {
    // Changes the source after the name of the file was read.
    $walker = $this->createWalker(function () use ($change): void {
      File::remove($this->source . '/directory' . ($change === 'directory link' ? '' : '/a.txt'));

      if ($change === 'directory link') {
        symlink(self::$sut . '/outside', $this->source . '/directory');
      }
      elseif ($change === 'file link') {
        symlink(self::$sut . '/outside/a.txt', $this->source . '/directory/a.txt');
      }
    });

    $report = (new FilesExporter())->export($this->createMap($action), $walker, new FilesTarget($this->target));

    $this->assertSame(['Files kept: 0', 'Files replaced with a dummy: 0'], array_slice($report->getLines(), 0, 2));
    $this->assertSame([], File::scandir($this->target));
  }

  public static function dataProviderChangedSource(): \Iterator {
    foreach (['keep', 'dummy'] as $action) {
      foreach (['deleted', 'file link', 'directory link'] as $change) {
        yield $action . ', ' . $change => [$action, $change];
      }
    }
  }

  #[DataProvider('dataProviderOpenedFrom')]
  public function testOpenedFrom(string $opened, bool $needs_descriptors, bool $expected): void {
    if ($needs_descriptors && !is_dir('/proc/self/fd')) {
      $this->markTestSkipped('Only Linux names the path of an open file.');
    }

    symlink(self::$sut . '/outside', $this->source . '/link');
    $source = (string) realpath($this->source);
    $handle = fopen($source . '/' . $opened, 'rb');
    $this->assertIsResource($handle);

    $exporter = new class() extends FilesExporter {

      /**
       * Make the check public.
       *
       * @param resource $handle
       *   The open file.
       * @param string $path
       *   The path.
       */
      public function check(mixed $handle, string $path): bool {
        return $this->isOpenedFrom($handle, $path);
      }

    };

    $this->assertSame($expected, $exporter->check($handle, $source . '/' . ($needs_descriptors ? $opened : 'directory/a.txt')));
    fclose($handle);
  }

  public static function dataProviderOpenedFrom(): \Iterator {
    yield 'same file' => ['directory/a.txt', FALSE, TRUE];
    yield 'other file' => ['link/a.txt', FALSE, FALSE];
    // The file and the path both go through the link, so their inodes match.
    yield 'link that is still there' => ['link/a.txt', TRUE, FALSE];
  }

  #[DataProvider('dataProviderFailedWrite')]
  public function testFailedWrite(string $name, string $expected_error): void {
    // Another file with the name of the copy, or a file in place of its
    // directory.
    $walker = $this->createWalker(function () use ($name): void {
      File::dump($this->target . '/' . $name, 'other');
    });

    try {
      (new FilesExporter())->export($this->createMap('keep'), $walker, new FilesTarget($this->target));
      $this->fail('An exception was expected.');
    }
    catch (FilesException $exception) {
      $this->assertSame(sprintf($expected_error, $this->target), $exception->getMessage());
    }

    $this->assertDirectoryDoesNotExist($this->target);
  }

  public static function dataProviderFailedWrite(): \Iterator {
    yield 'existing file' => ['directory/a.txt', 'Cannot write "%s/directory/a.txt": File exists.'];
    yield 'file in place of a directory' => ['directory', 'Cannot write "%s/directory": File exists.'];
  }

  public function testMissingReplacement(): void {
    File::dump(self::$sut . '/dummy.txt', 'dummy');
    $map = $this->createMap(['file' => self::$sut . '/dummy.txt']);
    File::remove(self::$sut . '/dummy.txt');

    try {
      (new FilesExporter())->export($map, new FileWalker($this->source), new FilesTarget($this->target));
      $this->fail('An exception was expected.');
    }
    catch (FilesException $exception) {
      $this->assertSame(sprintf('Cannot read "%s/dummy.txt": No such file or directory.', self::$sut), $exception->getMessage());
    }

    $this->assertDirectoryDoesNotExist($this->target);
  }

  public function testConcurrentRuns(): void {
    File::mkdir($this->target);
    $first = new FilesTarget($this->target);
    $second = new FilesTarget($this->target);
    $first->open($this->source);
    $first->write('a.txt', ['a'], 0644, 1);

    try {
      $second->open($this->source);
      $this->fail('An exception was expected.');
    }
    catch (ConfigException $exception) {
      $this->assertStringContainsString('is not empty.', $exception->getMessage());
    }
    finally {
      $second->close();
    }

    $first->commit();
    $first->close();
    $this->assertSame(['a.txt'], array_values(array_diff(scandir($this->target) ?: [], ['.', '..'])));
  }

  #[DataProvider('dataProviderReplacedDirectory')]
  public function testReplacedDirectory(string $replaced, string $path): void {
    $target = new FilesTarget($this->target);
    $target->open($this->source);
    $target->write('directory/a.txt', ['a'], 0644, 1);
    rename($this->target . $replaced, self::$sut . '/moved');
    symlink(self::$sut . '/outside', $this->target . $replaced);

    try {
      $target->write($path, ['b'], 0644, 1);
      $this->fail('An exception was expected.');
    }
    catch (FilesException $exception) {
      $this->assertStringEndsWith('was moved or replaced during the run.', $exception->getMessage());
    }
    finally {
      $target->close();
    }

    $this->assertSame(['a.txt'], array_values(array_diff(scandir(self::$sut . '/outside') ?: [], ['.', '..'])));
    $this->assertStringEqualsFile(self::$sut . '/outside/a.txt', 'real-secret');
  }

  public static function dataProviderReplacedDirectory(): \Iterator {
    yield 'target' => ['', 'b.txt'];
    yield 'directory in the target' => ['/directory', 'directory/b.txt'];
    yield 'new directory in a replaced one' => ['/directory', 'directory/new/b.txt'];
  }

  public function testCommitOfReplacedTarget(): void {
    $target = new FilesTarget($this->target);
    $target->open($this->source);
    rename($this->target, self::$sut . '/moved');
    symlink(self::$sut . '/outside', $this->target);

    try {
      $target->commit();
      $this->fail('An exception was expected.');
    }
    catch (FilesException $exception) {
      $this->assertStringEndsWith('was moved or replaced during the run.', $exception->getMessage());
    }
    finally {
      $target->close();
    }

    $this->assertFileExists(self::$sut . '/outside/a.txt');
  }

  #[DataProvider('dataProviderNewTargetReplaced')]
  public function testNewTargetReplaced(bool $is_link): void {
    $moved = self::$sut . '/moved';
    $other = File::mkdir(self::$sut . '/other-target');
    $target = new class($this->target, $moved, $other, $is_link) extends FilesTarget {

      public function __construct(string $path, protected string $moved, protected string $other, protected bool $isLink) {
        parent::__construct($path);
      }

      /**
       * Replace the directory right after it is created.
       *
       * Only the root user can change an owner, so the status gets another one.
       */
      protected function getTargetStatus(): array {
        if ($this->isLink) {
          rename($this->target, $this->moved);
          symlink($this->other, $this->target);

          return parent::getTargetStatus();
        }

        $status = parent::getTargetStatus();
        $status['uid']++;

        return $status;
      }

    };

    File::remove($this->target);

    try {
      $target->open($this->source);
      $this->fail('An exception was expected.');
    }
    catch (FilesException $exception) {
      $this->assertStringEndsWith('was moved or replaced during the run.', $exception->getMessage());
    }
    finally {
      $target->close();
    }

    $this->assertSame([], File::scandir($other));
    $this->assertSame($is_link, is_link($this->target));
    $this->assertSame($is_link, file_exists($this->target));
  }

  public static function dataProviderNewTargetReplaced(): \Iterator {
    yield 'link' => [TRUE];
    yield 'directory of another user' => [FALSE];
  }

  public function testTargetReplacedBeforeItsPermissionsAreSet(): void {
    $moved = self::$sut . '/moved';
    $outside = self::$sut . '/outside';
    chmod($outside, 0700);
    $target = new class($this->target, $moved, $outside) extends FilesTarget {

      public function __construct(string $path, protected string $moved, protected string $outside) {
        parent::__construct($path);
      }

      /**
       * Replace the directory with a link right after the check.
       */
      protected function checkDirectory(string $path): void {
        parent::checkDirectory($path);
        rename($this->target, $this->moved);
        symlink($this->outside, $this->target);
      }

    };
    $target->open($this->source);

    try {
      $target->commit();
      $this->fail('An exception was expected.');
    }
    catch (FilesException $exception) {
      $this->assertStringStartsWith('Cannot write "', $exception->getMessage());
    }
    finally {
      $target->close();
    }

    clearstatcache();
    $this->assertSame('700', decoct((int) fileperms($outside) & 0777));
    $this->assertSame('700', decoct((int) fileperms($moved) & 0777));
    $this->assertFileExists($outside . '/a.txt');
  }

  #[DataProvider('dataProviderRootPermissions')]
  public function testRootPermissions(int $permissions, int $umask, int $expected): void {
    chmod($this->source, $permissions);
    $previous = umask($umask);
    $target = new FilesTarget($this->target);

    try {
      $target->open($this->source);
      $target->write('a.txt', ['a'], 0644, 1);
      clearstatcache();
      $this->assertSame('700', decoct((int) fileperms($this->target) & 0777));
      $target->commit();
    }
    finally {
      $target->close();
      umask($previous);
    }

    clearstatcache();
    $this->assertSame(decoct($expected), decoct((int) fileperms($this->target) & 0777));
  }

  public static function dataProviderRootPermissions(): \Iterator {
    yield 'private source' => [0700, 0, 0700];
    yield 'source of a group' => [0750, 0022, 0750];
    yield 'open source' => [0777, 0022, 0755];
    yield 'source without write access' => [0555, 0022, 0755];
  }

  public function testPermissionsOfReplacedFile(): void {
    $setter = new class() {

      use OpenFileTrait;

      /**
       * Make the method public.
       *
       * @param resource $handle
       *   The open file.
       * @param string $path
       *   The path.
       * @param int $permissions
       *   The permissions.
       */
      public function set(mixed $handle, string $path, int $permissions): void {
        $this->setOpenFilePermissions($handle, $path, $permissions);
      }

    };
    $path = $this->source . '/directory/a.txt';
    $outside = self::$sut . '/outside/a.txt';
    chmod($outside, 0600);
    $handle = fopen($path, 'rb');
    $this->assertIsResource($handle);

    $setter->set($handle, $path, 0640);
    clearstatcache();
    $this->assertSame('640', decoct((int) fileperms($path) & 0777));

    unlink($path);
    symlink($outside, $path);
    $setter->set($handle, $path, 0644);
    fclose($handle);
    clearstatcache();
    $this->assertSame('600', decoct((int) fileperms($outside) & 0777));
  }

  public function testDummyIsGeneratedOnce(): void {
    for ($i = 0; $i < 200; $i++) {
      File::dump($this->source . '/' . $i . '.txt', 'real-secret');
    }

    $counter = new class() extends TextFile {

      /**
       * The number of files that were created.
       */
      public int $count = 0;

      /**
       * {@inheritdoc}
       */
      #[\Override]
      public function create(string $extension, DummyText $text): string {
        $this->count++;

        return parent::create($extension, $text);
      }

    };

    foreach (['first', 'second'] as $run) {
      $exporter = new FilesExporter(new DummyGenerator(textFile: $counter), new DummyCache(self::$sut . '/cache', '1.2.3'));
      $report = $exporter->export($this->createMap('dummy'), new FileWalker($this->source), new FilesTarget($this->target . '-' . $run));

      $this->assertContains('Files replaced with a dummy: 201', $report->getLines());
      $this->assertSame(1, $counter->count, $run);
      $this->assertStringEqualsFile($this->target . '-' . $run . '/199.txt', "This is a dummy file.\n");
    }
  }

  public function testCleanupProcessNeedsMarker(): void {
    File::dump($this->target . '/a.txt', 'a');

    $this->startCleanup()->stop();

    $this->assertFileExists($this->target . '/a.txt');
  }

  public function testCleanupProcessRemovesContent(): void {
    File::dump($this->target . '/directory/a.txt', 'a');
    File::dump($this->target . '/.sanitizer-0.tmp', '');

    $this->startCleanup()->stop();

    $this->assertDirectoryDoesNotExist($this->target);
  }

  public function testCleanupProcessIgnoresReplacedTarget(): void {
    $moved = self::$sut . '/moved';
    $outside = self::$sut . '/outside';
    File::dump($this->target . '/a.txt', 'a');
    File::dump($this->target . '/.sanitizer-0.tmp', '');
    File::dump($outside . '/.sanitizer-0.tmp', '');

    $process = $this->startCleanup();
    rename($this->target, $moved);
    symlink($outside, $this->target);
    $process->stop();

    $this->assertFileExists($outside . '/a.txt');
    $this->assertFileExists($outside . '/.sanitizer-0.tmp');
    $this->assertSame(['.', '..'], scandir($moved));
  }

  /**
   * Start the process that removes an incomplete copy, as the target does.
   */
  protected function startCleanup(): CleanupProcess {
    $script = (new \ReflectionClassConstant(FilesTarget::class, 'CLEANUP_SCRIPT'))->getValue();
    $this->assertIsString($script);
    $previous = (string) getcwd();
    $process = new CleanupProcess();
    chdir($this->target);

    try {
      $process->start($script, [$this->target, '.sanitizer-0.tmp', 'new']);
    }
    finally {
      chdir($previous);
    }

    return $process;
  }

  #[DataProvider('dataProviderArchiveWithChangedSize')]
  public function testArchiveWithChangedSize(int $size, int $new_size, int $expected_filled): void {
    $content = $size > 0 ? random_bytes($size) : '';
    $new_content = $new_size > 0 ? random_bytes($new_size) : '';
    File::dump($this->source . '/directory/a.txt', $content);
    File::dump($this->source . '/directory/b.txt', 'b');
    File::dump($this->source . '/other/c.txt', 'c');

    // Changes the file after its header was written.
    $exporter = new class($this->source . '/directory/a.txt', $new_content) extends FilesExporter {

      public function __construct(protected string $path, protected string $content) {
        parent::__construct();
      }

      /**
       * {@inheritdoc}
       */
      #[\Override]
      protected function read(mixed $handle, string $path): \Generator {
        if ($path === realpath($this->path)) {
          file_put_contents($this->path, $this->content);
        }

        yield from parent::read($handle, $path);
      }

    };

    $target = new TarTarget(self::$sut . '/copy.tar');
    $report = $exporter->export($this->createMap('keep'), new FileWalker($this->source), $target);

    $this->assertSame('Files kept: 3', $report->getLines()[0]);
    $this->assertSame($expected_filled, $target->getFilledCount());
    File::mkdir($this->target);
    (new Process(['tar', '-xf', self::$sut . '/copy.tar', '-C', $this->target]))->mustRun();
    $this->assertSame(str_pad(substr($new_content, 0, $size), $size, "\0"), File::read($this->target . '/directory/a.txt'));
    $this->assertSame('b', File::read($this->target . '/directory/b.txt'));
    $this->assertSame('c', File::read($this->target . '/other/c.txt'));
  }

  public static function dataProviderArchiveWithChangedSize(): \Iterator {
    yield 'same size' => [1000, 1000, 0];
    yield 'longer' => [1000, 5000, 0];
    yield 'longer by more than 1 chunk' => [1000, 2_500_000, 0];
    yield 'longer after a full block' => [512, 513, 0];
    yield 'no longer empty' => [0, 1000, 0];
    yield 'shorter' => [1000, 10, 1];
    yield 'shorter by more than 1 chunk' => [2_500_000, 10, 1];
    yield 'emptied' => [1000, 0, 1];
  }

  public function testSecondArchive(): void {
    $target = new TarTarget(self::$sut . '/copy.tar');

    foreach ([1, 2] as $run) {
      $target->open($this->source);
      $target->write('directory/a.txt', ['a'], 0644, 2);
      $target->commit();
      $target->close();

      $this->assertSame(1, $target->getFilledCount(), 'Run ' . $run);
      $this->assertStringStartsWith("directory/\0", File::read(self::$sut . '/copy.tar'));
    }
  }

  public function testArchiveIsNotOpen(): void {
    $this->expectException(\LogicException::class);
    $this->expectExceptionMessage('The archive is not open.');

    (new TarTarget(self::$sut . '/copy.tar'))->commit();
  }

  public function testUnwritableArchive(): void {
    $this->expectException(FilesException::class);
    $this->expectExceptionMessage('Cannot write the archive: No such file or directory.');

    (new FilesExporter())->export($this->createMap('keep'), new FileWalker($this->source), new TarTarget(self::$sut . '/missing/copy.tar'));
  }

  public function testArchiveOfLargeFile(): void {
    $size = 9 * 1024 ** 3;
    // The program lists the header, and then fails because the content is
    // missing.
    $process = new Process(['tar', '-tvf', '-'], input: TarHeader::create('large.bin', $size));
    $process->run();

    $this->assertStringContainsString((string) $size, $process->getOutput(), $process->getErrorOutput());
  }

  #[DataProvider('dataProviderMemory')]
  public function testMemory(bool $is_archive): void {
    $this->export(self::$sut . '/copy-0', $is_archive);
    $small = $this->export(self::$sut . '/copy-1', $is_archive);

    for ($i = 0; $i < 3000; $i++) {
      touch($this->source . '/' . str_repeat('a', 200) . $i . '.txt');
    }

    // The names alone take more than 600 KB.
    $this->assertLessThan($small + 128 * 1024, $this->export(self::$sut . '/copy-2', $is_archive));
  }

  public static function dataProviderMemory(): \Iterator {
    yield 'directory' => [FALSE];
    yield 'archive' => [TRUE];
  }

  /**
   * Export the source and get the most memory that the export used.
   */
  protected function export(string $target, bool $is_archive): int {
    $map = $this->createMap('keep');
    $memory = memory_get_usage();
    memory_reset_peak_usage();
    (new FilesExporter())->export($map, new FileWalker($this->source), $is_archive ? new TarTarget($target) : new FilesTarget($target));

    return memory_get_peak_usage() - $memory;
  }

  /**
   * Create a map with 1 action for all files.
   */
  protected function createMap(mixed $action): FilesMap {
    File::dump(self::$sut . '/sanitizer.yml', (string) json_encode(['sanitizer' => ['profile' => 'site'], 'profiles' => ['site' => ['files' => ['map' => ['**' => $action]]]]]));
    $profile = (new ProfileLoader())->load(self::$sut . '/sanitizer.yml', NULL);
    $this->assertInstanceOf(Profile::class, $profile);

    return FilesMap::create($profile);
  }

  /**
   * Create a walker that calls a function before it yields a file.
   */
  protected function createWalker(\Closure $change): FileWalker {
    return new class($this->source, $change) extends FileWalker {

      public function __construct(string $source, protected \Closure $change) {
        parent::__construct($source);
      }

      /**
       * {@inheritdoc}
       */
      #[\Override]
      public function walk(): \Generator {
        foreach (parent::walk() as $path) {
          ($this->change)();
          yield $path;
        }
      }

    };
  }

}
