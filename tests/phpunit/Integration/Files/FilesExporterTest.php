<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration\Files;

use AlexSkrypnyk\File\File;
use DrevOps\Sanitizer\Config\ConfigException;
use DrevOps\Sanitizer\Config\Profile;
use DrevOps\Sanitizer\Config\ProfileLoader;
use DrevOps\Sanitizer\Files\FileCallTrait;
use DrevOps\Sanitizer\Files\FilesException;
use DrevOps\Sanitizer\Files\FilesExporter;
use DrevOps\Sanitizer\Files\FilesMap;
use DrevOps\Sanitizer\Files\FilesTarget;
use DrevOps\Sanitizer\Files\FileWalker;
use DrevOps\Sanitizer\Process\CleanupProcess;
use DrevOps\Sanitizer\Tests\Integration\IntegrationTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Integration test for copies of a source that changes during the run.
 */
#[CoversClass(FilesExporter::class)]
#[CoversClass(FilesTarget::class)]
#[CoversTrait(FileCallTrait::class)]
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
    $first->write('a.txt', ['a'], 0644);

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

  public function testCleanupProcessNeedsMarker(): void {
    File::dump($this->target . '/a.txt', 'a');
    $script = (new \ReflectionClassConstant(FilesTarget::class, 'CLEANUP_SCRIPT'))->getValue();
    $this->assertIsString($script);

    $process = new CleanupProcess();
    $process->start($script, [$this->target, '.sanitizer-0.tmp', 'new']);
    $process->stop();

    $this->assertFileExists($this->target . '/a.txt');
  }

  public function testMemory(): void {
    $this->export(self::$sut . '/copy-0');
    $small = $this->export(self::$sut . '/copy-1');

    for ($i = 0; $i < 3000; $i++) {
      touch($this->source . '/' . str_repeat('a', 200) . $i . '.txt');
    }

    // The names alone take more than 600 KB.
    $this->assertLessThan($small + 128 * 1024, $this->export(self::$sut . '/copy-2'));
  }

  /**
   * Export the source and get the most memory that the export used.
   */
  protected function export(string $target): int {
    $map = $this->createMap('keep');
    $memory = memory_get_usage();
    memory_reset_peak_usage();
    (new FilesExporter())->export($map, new FileWalker($this->source), new FilesTarget($target));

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
