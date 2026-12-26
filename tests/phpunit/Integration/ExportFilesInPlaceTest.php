<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration;

use AlexSkrypnyk\File\File;
use AlexSkrypnyk\PhpunitHelpers\Traits\EnvTrait;
use DrevOps\Sanitizer\Application;
use DrevOps\Sanitizer\Command\ExportFilesCommand;
use DrevOps\Sanitizer\Config\ProfileLoader;
use DrevOps\Sanitizer\Files\FilesCounts;
use DrevOps\Sanitizer\Files\FilesException;
use DrevOps\Sanitizer\Files\FilesExporter;
use DrevOps\Sanitizer\Files\FilesMap;
use DrevOps\Sanitizer\Files\FileWalker;
use DrevOps\Sanitizer\Files\InPlaceTarget;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Process\Process;

/**
 * Integration test for the "--in-place" option of the "export files" command.
 */
#[CoversClass(ExportFilesCommand::class)]
#[CoversClass(FilesCounts::class)]
#[CoversClass(FilesExporter::class)]
#[CoversClass(FileWalker::class)]
#[CoversClass(InPlaceTarget::class)]
#[Group('command')]
#[Group('files')]
final class ExportFilesInPlaceTest extends IntegrationTestCase {

  use EnvTrait;

  protected const array VARIABLES = ['SANITIZER_CONFIG', 'SANITIZER_PROFILE', 'SANITIZER_FILES_EXCLUDE', 'SANITIZER_FILES_IN_PLACE', 'SANITIZER_CACHE_DIR'];

  protected const string DUMMY = "This is a dummy file.\n";

  /**
   * The name of a temporary file.
   */
  protected const string LEFTOVER = '.sanitizer-0123456789abcdef.tmp';

  /**
   * The directory to change.
   */
  protected string $source;

  protected function setUp(): void {
    parent::setUp();

    self::envUnsetMultiple(self::VARIABLES);
    self::envSet('SANITIZER_CACHE_DIR', self::$sut . '/cache');
    $this->source = self::$sut . '/files';
    File::mkdir($this->source);
  }

  protected function tearDown(): void {
    if (is_dir($this->source . '/locked')) {
      chmod($this->source . '/locked', 0755);
    }

    self::envUnsetMultiple(self::VARIABLES);

    parent::tearDown();
  }

  #[DataProvider('dataProviderInPlace')]
  public function testInPlace(array $arguments, array $variables): void {
    self::envSetMultiple($variables);

    foreach (['0', 'keep/a.txt', 'private/b.txt', "private/line\nbreak.txt", 'forms/leave.pdf', 'styles/unknown.xyz', 'tmp/deep/c.txt', 'logs/d.txt'] as $name) {
      File::dump($this->source . '/' . $name, 'real-secret ' . $name);
    }

    File::mkdir($this->source . '/empty');
    File::dump(self::$sut . '/dummies/form.pdf', 'The form of the project');
    File::dump(self::$sut . '/outside/e.txt', 'outside');
    symlink(self::$sut . '/outside/e.txt', $this->source . '/link.txt');
    symlink(self::$sut . '/outside', $this->source . '/private/link');
    // The other name of a file with 2 names keeps its content.
    link($this->source . '/private/b.txt', self::$sut . '/outside/hard-link.txt');

    $tester = $this->runCommand("{'keep/**': keep, 'forms/**': {file: dummies/form.pdf}, 'tmp/**': exclude}", $arguments + ['--exclude' => 'logs/**']);

    $this->assertSame("Files kept: 1\nFiles replaced with a dummy: 4\nFiles replaced with a file of the project: 1\nFiles deleted: 2\nLinks not changed: 2\nSockets, pipes and devices not changed: 0\nKept files with more than 1 name (hard links): 0\n", $tester->getErrorOutput());
    $this->assertSame('', $tester->getDisplay());
    $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
    $expected = [
      '0' => '',
      'forms/leave.pdf' => 'The form of the project',
      'keep/a.txt' => 'real-secret keep/a.txt',
      'link.txt' => self::$sut . '/outside/e.txt',
      'private/b.txt' => self::DUMMY,
      "private/line\nbreak.txt" => self::DUMMY,
      'private/link' => self::$sut . '/outside',
      'styles/unknown.xyz' => '',
    ];
    ksort($expected, SORT_STRING);
    $this->assertSame($expected, $this->readTree());
    $this->assertDirectoryExists($this->source . '/empty');
    $this->assertStringEqualsFile(self::$sut . '/outside/e.txt', 'outside');
    $this->assertStringEqualsFile(self::$sut . '/outside/hard-link.txt', 'real-secret private/b.txt');
  }

  public function testFilesWithMoreNames(): void {
    foreach (['a.txt', 'b.txt', 'c.txt'] as $name) {
      File::dump(self::$sut . '/outside/' . $name, 'outside ' . $name);
      link(self::$sut . '/outside/' . $name, $this->source . '/' . $name);
    }

    $tester = $this->runCommand('{a.txt: keep, b.txt: keep}', ['--in-place' => TRUE]);

    $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
    $this->assertStringStartsWith("Warning: 2 of the kept files have more than 1 name (hard links). The other name can be outside the source, so check that you can share their content.\n", $tester->getErrorOutput());
    $this->assertStringEndsWith("\nKept files with more than 1 name (hard links): 2\n", $tester->getErrorOutput());
    $this->assertSame(['a.txt' => 'outside a.txt', 'b.txt' => 'outside b.txt', 'c.txt' => self::DUMMY], $this->readTree());
    $this->assertStringEqualsFile(self::$sut . '/outside/c.txt', 'outside c.txt');
  }

  public static function dataProviderInPlace(): \Iterator {
    yield 'option' => [['--in-place' => TRUE], []];
    yield 'variable' => [[], ['SANITIZER_FILES_IN_PLACE' => '1']];
  }

  public function testPermissions(): void {
    $expected = ['a.txt' => 0600, 'b.txt' => 0440, 'c.txt' => 0777, 'd.txt' => 0666];

    foreach ($expected as $name => $permissions) {
      File::dump($this->source . '/' . $name, 'real-secret');
      chmod($this->source . '/' . $name, $permissions);
    }

    $umask = umask(0027);

    try {
      $tester = $this->runCommand('{}', ['--in-place' => TRUE]);
      $this->assertSame(0027, umask());
    }
    finally {
      umask($umask);
    }

    $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
    $this->assertSame(array_fill_keys(array_keys($expected), self::DUMMY), $this->readTree());

    foreach ($expected as $name => $permissions) {
      $this->assertSame(decoct($permissions), decoct((int) fileperms($this->source . '/' . $name) & 0777), $name);
    }
  }

  #[DataProvider('dataProviderRefused')]
  public function testRefused(string $map, array $arguments, array $variables, string $expected_error): void {
    self::envSetMultiple($variables);
    File::dump($this->source . '/a.txt', 'real-secret');
    File::dump($this->source . '/dummies/form.txt', 'form');
    File::dump($this->source . '/' . self::LEFTOVER, 'leftover');
    File::copy($this->source . '/a.txt', self::$sut . '/other.txt');
    $this->writeConfig($map, $this->source . '/config/sanitizer.yml');
    $before = $this->readTree();

    foreach (['directory', '--config', '--cache-dir'] as $name) {
      if (isset($arguments[$name])) {
        $is_url = str_starts_with((string) $arguments[$name], 'file://');
        $arguments[$name] = ($is_url ? 'file://' : '') . self::$sut . '/' . substr((string) $arguments[$name], $is_url ? 7 : 0);
      }
    }

    $tester = $this->runCommand($map, $arguments);

    $this->assertStringContainsString($expected_error, $tester->getErrorOutput());
    $this->assertSame(Command::INVALID, $tester->getStatusCode());
    $this->assertSame($before, $this->readTree());
    $this->assertDirectoryDoesNotExist(self::$sut . '/copy');
  }

  public static function dataProviderRefused(): \Iterator {
    $in_place = ['--in-place' => TRUE];
    yield 'target directory' => ['{}', $in_place + ['directory' => 'copy'], [], 'A target directory and "--in-place" cannot be used together.'];
    yield 'target directory with the variable' => ['{}', ['directory' => 'copy'], ['SANITIZER_FILES_IN_PLACE' => '1'], 'A target directory and "--in-place" cannot be used together.'];
    yield 'wrong variable' => ['{}', [], ['SANITIZER_FILES_IN_PLACE' => 'maybe'], 'The "SANITIZER_FILES_IN_PLACE" variable has to be "1" or "0".'];
    yield 'cache in the source' => ['{}', $in_place + ['--cache-dir' => 'files/cache'], [], 'files/cache" is inside the source or the target.'];
    yield 'wrong last line' => ["{'**': dummy, a.txt: kep}", $in_place, [], 'its action is unknown.'];
    yield 'wrong exclude' => ['{}', $in_place + ['--exclude' => 'tmp/'], [], 'The path pattern "tmp/" is wrong'];
    yield 'replacement file in the source' => ["{'*.txt': {file: files/dummies/form.txt}}", $in_place, [], 'files/dummies/form.txt" is inside the source.'];
    yield 'configuration in the source' => ['{}', $in_place + ['--config' => 'files/config/sanitizer.yml'], [], 'files/config/sanitizer.yml" is inside the source.'];
    yield 'URL of a configuration in the source' => ['{}', $in_place + ['--config' => 'file://files/config/sanitizer.yml'], [], 'files/config/sanitizer.yml" cannot be found on the disk.'];
  }

  public function testNoInPlaceWritesCopy(): void {
    self::envSet('SANITIZER_FILES_IN_PLACE', '1');
    File::dump($this->source . '/a.txt', 'real-secret');

    $tester = $this->runCommand('{}', ['--no-in-place' => TRUE, 'directory' => self::$sut . '/copy']);

    $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
    $this->assertSame(['a.txt' => 'real-secret'], $this->readTree());
    $this->assertStringEqualsFile(self::$sut . '/copy/a.txt', self::DUMMY);
  }

  public function testStoppedRunIsFinishedByNextRun(): void {
    for ($i = 0; $i < 10; $i++) {
      File::dump($this->source . sprintf('/%d/a.txt', $i), 'real-secret');
      File::dump($this->source . sprintf('/%d/b.log', $i), 'real-secret');
    }

    $map = $this->createMap("{'**/*.log': exclude}");
    $count = 0;
    $walker = $this->createWalker(static function () use (&$count): void {
      if (++$count > 8) {
        throw new FilesException('Stopped.');
      }
    });

    try {
      (new FilesExporter())->exportInPlace($map, $walker);
      $this->fail('An exception was expected.');
    }
    catch (FilesException $exception) {
      $this->assertSame('Stopped.', $exception->getMessage());
    }

    $this->assertContains('real-secret', $this->readTree());
    File::dump($this->source . '/' . self::LEFTOVER, 'half');
    File::dump($this->source . '/3/' . self::LEFTOVER, 'half');

    (new FilesExporter())->exportInPlace($map, new FileWalker($this->source));
    $tree = $this->readTree();
    $names = [];

    for ($i = 0; $i < 10; $i++) {
      $names[] = $i . '/a.txt';
      $this->assertSame(self::DUMMY, $tree[$i . '/a.txt']);
    }

    $this->assertEqualsCanonicalizing($names, array_map(strval(...), array_keys($tree)));

    (new FilesExporter())->exportInPlace($map, new FileWalker($this->source));
    $this->assertSame($tree, $this->readTree());
  }

  #[Group('gd')]
  public function testRepeatedRunKeepsImageSize(): void {
    $image = imagecreatetruecolor(300, 200);
    imagepng($image, $this->source . '/a.png');
    $before = $this->readTree();

    $this->runCommand('{}', ['--in-place' => TRUE]);
    $after = $this->readTree();
    $this->runCommand('{}', ['--in-place' => TRUE]);

    $this->assertNotSame($before, $after);
    $this->assertSame($after, $this->readTree());
    $this->assertSame([300, 200], array_slice((array) getimagesize($this->source . '/a.png'), 0, 2));
  }

  public function testKilledRun(): void {
    // The file takes no space, but writing all of it takes many seconds.
    $file = fopen(self::$sut . '/big.txt', 'wb');
    $this->assertIsResource($file);
    ftruncate($file, 20 * 1024 ** 3);
    fclose($file);
    File::dump($this->source . '/a.txt', 'real-secret');
    $this->writeConfig("{'**': {file: big.txt}}");

    $process = new Process([PHP_BINARY, self::$root . '/bin/sanitizer', 'export', 'files', '--in-place', '--config=' . self::$sut . '/sanitizer.yml', '--cache-dir=' . self::$sut . '/cache', $this->source]);
    $process->start();
    $leftovers = [];

    for ($i = 0; $i < 1000 && $leftovers === []; $i++) {
      usleep(10000);
      $leftovers = glob($this->source . '/.sanitizer-*.tmp') ?: [];
    }

    $process->signal(9);
    $process->wait();

    $this->assertCount(1, $leftovers, $process->getErrorOutput());
    $this->assertFileExists($leftovers[0]);
    $this->assertStringEqualsFile($this->source . '/a.txt', 'real-secret');

    $tester = $this->runCommand('{}', ['--in-place' => TRUE]);

    $this->assertStringStartsWith("Files kept: 0\nFiles replaced with a dummy: 1\n", $tester->getErrorOutput());
    $this->assertSame(['a.txt' => self::DUMMY], $this->readTree());
  }

  public function testNoFileIsSkippedInBigDirectory(): void {
    // Changes to a directory that is still being read can hide its next names.
    for ($i = 0; $i < 3000; $i++) {
      File::dump($this->source . sprintf('/%d.%s', $i, $i % 2 === 0 ? 'txt' : 'log'), 'real-secret');
    }

    $tester = $this->runCommand("{'*.log': exclude}", ['--in-place' => TRUE]);

    $this->assertStringContainsString("Files replaced with a dummy: 1500\n", $tester->getErrorOutput());
    $this->assertStringContainsString("Files deleted: 1500\n", $tester->getErrorOutput());
    $tree = $this->readTree();
    $this->assertCount(1500, $tree);
    $this->assertSame([self::DUMMY], array_values(array_unique($tree)));
  }

  #[DataProvider('dataProviderLockedDirectory')]
  public function testLockedDirectory(string $map, string $expected_error): void {
    if (posix_geteuid() === 0) {
      $this->markTestSkipped('The root user can write to every directory.');
    }

    File::dump($this->source . '/locked/a.txt', 'real-secret');
    chmod($this->source . '/locked', 0555);

    $tester = $this->runCommand($map, ['--in-place' => TRUE]);

    $this->assertStringContainsString($expected_error, $tester->getErrorOutput());
    $this->assertStringNotContainsString('Files kept', $tester->getErrorOutput());
    $this->assertSame(Command::FAILURE, $tester->getStatusCode());
    $this->assertSame(['locked/a.txt' => 'real-secret'], $this->readTree());
  }

  public static function dataProviderLockedDirectory(): \Iterator {
    yield 'replace' => ['{}', '/files/locked/a.txt": Permission denied.'];
    yield 'delete' => ["{'**': exclude}", 'Cannot delete "'];
  }

  #[DataProvider('dataProviderSwappedDirectory')]
  public function testSwappedDirectory(string $map): void {
    File::dump($this->source . '/directory/a.txt', 'real-secret');
    File::dump(self::$sut . '/outside/a.txt', 'outside');
    $walker = $this->createWalker(function (): void {
      File::remove($this->source . '/directory');
      symlink(self::$sut . '/outside', $this->source . '/directory');
    });

    try {
      (new FilesExporter())->exportInPlace($this->createMap($map), $walker);
      $this->fail('An exception was expected.');
    }
    catch (FilesException $exception) {
      $this->assertStringContainsString('/directory" was moved or replaced during the run.', $exception->getMessage());
    }

    $this->assertSame(['a.txt'], array_values(array_diff(scandir(self::$sut . '/outside') ?: [], ['.', '..'])));
    $this->assertStringEqualsFile(self::$sut . '/outside/a.txt', 'outside');
  }

  public static function dataProviderSwappedDirectory(): \Iterator {
    yield 'replace' => ['{}'];
    yield 'delete' => ["{'**': exclude}"];
  }

  #[DataProvider('dataProviderChangedFile')]
  public function testChangedFile(bool $is_link): void {
    File::dump($this->source . '/a.txt', 'real-secret');
    File::dump(self::$sut . '/outside.txt', 'outside');
    $walker = $this->createWalker(function () use ($is_link): void {
      File::remove($this->source . '/a.txt');

      if ($is_link) {
        symlink(self::$sut . '/outside.txt', $this->source . '/a.txt');
      }
    });

    try {
      (new FilesExporter())->exportInPlace($this->createMap('{}'), $walker);
      $this->fail('An exception was expected.');
    }
    catch (FilesException $exception) {
      $this->assertStringContainsString('/a.txt" was moved, deleted or replaced during the run.', $exception->getMessage());
    }

    $this->assertSame($is_link ? ['a.txt' => self::$sut . '/outside.txt'] : [], $this->readTree());
    $this->assertStringEqualsFile(self::$sut . '/outside.txt', 'outside');
  }

  public static function dataProviderChangedFile(): \Iterator {
    yield 'deleted' => [FALSE];
    yield 'link' => [TRUE];
  }

  #[DataProvider('dataProviderMovedFileEndsRun')]
  public function testMovedFileEndsRun(bool $is_link): void {
    File::dump($this->source . '/a.txt', 'real-secret');
    File::dump($this->source . '/b.txt', 'real-secret');
    $is_first = TRUE;
    // Removes the file that comes next, after its name was stored.
    $walker = $this->createWalker(function (string $path) use (&$is_first, $is_link): void {
      if ($is_first) {
        $is_first = FALSE;
        $next = $this->source . '/' . ($path === 'a.txt' ? 'b.txt' : 'a.txt');
        rename($next, self::$sut . '/moved.txt');

        if ($is_link) {
          symlink(self::$sut . '/moved.txt', $next);
        }
      }
    });

    $this->expectException(FilesException::class);
    $this->expectExceptionMessage('.txt" was moved, deleted or replaced during the run, or its path is too long.');
    (new FilesExporter())->exportInPlace($this->createMap('{}'), $walker);
  }

  public static function dataProviderMovedFileEndsRun(): \Iterator {
    yield 'moved' => [FALSE];
    yield 'replaced with a link' => [TRUE];
  }

  public function testSwappedTemporaryFile(): void {
    File::dump($this->source . '/a.txt', 'real-secret');
    chmod($this->source . '/a.txt', 0777);
    File::dump(self::$sut . '/outside.txt', 'outside');
    chmod(self::$sut . '/outside.txt', 0600);
    $target = new InPlaceTarget();
    $source = $target->resolve($this->source);
    $chunks = static function () use ($source): \Generator {
      yield 'new';
      $temporary = (glob($source . '/.sanitizer-*.tmp') ?: [''])[0];
      unlink($temporary);
      symlink(self::$sut . '/outside.txt', $temporary);
    };

    $target->replace($source . '/a.txt', $chunks());

    clearstatcache();
    $this->assertSame(0600, fileperms(self::$sut . '/outside.txt') & 0777);
    $this->assertStringEqualsFile(self::$sut . '/outside.txt', 'outside');
  }

  public function testDirectorySwappedDuringWrite(): void {
    File::dump($this->source . '/directory/a.txt', 'real-secret');
    File::dump(self::$sut . '/outside/a.txt', 'outside');
    $target = new InPlaceTarget();
    $source = $target->resolve($this->source);
    $chunks = static function () use ($source): \Generator {
      yield 'new';
      rename($source . '/directory', $source . '/moved');
      symlink(self::$sut . '/outside', $source . '/directory');
    };
    $current = getcwd();

    $target->replace($source . '/directory/a.txt', $chunks());

    $this->assertSame($current, getcwd());
    $this->assertStringEqualsFile($source . '/moved/a.txt', 'new');
    $this->assertSame(['a.txt'], array_values(array_diff(scandir(self::$sut . '/outside') ?: [], ['.', '..'])));
    $this->assertStringEqualsFile(self::$sut . '/outside/a.txt', 'outside');
  }

  public function testRelativeSourceAndUnusualNames(): void {
    foreach (['data:a.txt', ' .txt', "\xFF.txt", '-rf.txt'] as $name) {
      // Some file systems refuse a name that isn't UTF-8.
      if (@file_put_contents($this->source . '/' . $name, 'real-secret') === FALSE) {
        @unlink($this->source . '/' . $name);
      }
    }

    $count = count($this->readTree());
    $current = (string) getcwd();
    chdir(self::$sut);

    try {
      $tester = $this->runCommand('{}', ['--in-place' => TRUE, 'source' => 'files']);
    }
    finally {
      chdir($current);
    }

    $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getErrorOutput());
    $this->assertCount($count, $this->readTree());
    $this->assertSame([self::DUMMY], array_values(array_unique($this->readTree())));
  }

  public function testFailedContentLeavesOriginal(): void {
    File::dump($this->source . '/a.txt', 'real-secret');
    $chunks = static function (): \Generator {
      yield 'half';

      throw new FilesException('Failed.');
    };

    try {
      $target = new InPlaceTarget();
      $target->replace($target->resolve($this->source) . '/a.txt', $chunks());
      $this->fail('An exception was expected.');
    }
    catch (FilesException $exception) {
      $this->assertSame('Failed.', $exception->getMessage());
    }

    $this->assertSame(['a.txt' => 'real-secret'], $this->readTree());
  }

  #[DataProvider('dataProviderIsTemporary')]
  public function testIsTemporary(string $path, bool $expected): void {
    $this->assertSame($expected, (new InPlaceTarget())->isTemporary($path));
  }

  public static function dataProviderIsTemporary(): \Iterator {
    yield 'temporary file' => ['/files/' . self::LEFTOVER, TRUE];
    yield 'other file' => ['/files/a.tmp', FALSE];
    yield 'short name' => ['/files/.sanitizer-0123.tmp', FALSE];
    yield 'line break at the end' => ['/files/' . self::LEFTOVER . "\n", FALSE];
    yield 'name of the directory' => ['/' . self::LEFTOVER . '/a.txt', FALSE];
  }

  public function testWrongNumberOfStoredNames(): void {
    $walker = new class($this->source) extends FileWalker {

      /**
       * {@inheritdoc}
       */
      #[\Override]
      public function walkForChanges(): \Generator {
        // The null byte makes 2 names from 1.
        foreach ($this->storeNames(["a\0file/b"], $this->source . '/') as $name) {
          yield $name;
        }
      }

    };

    $this->expectException(FilesException::class);
    $this->expectExceptionMessage('Cannot store the names of the files.');
    iterator_count($walker->walkForChanges());
  }

  public function testNamesDoNotStayInMemory(): void {
    for ($i = 0; $i < 3000; $i++) {
      touch($this->source . '/' . str_repeat('a', 200) . $i . '.txt');
    }

    $walker = new class($this->source) extends FileWalker {

      protected const int NAMES_MEMORY = 64 * 1024;

    };
    $memory = memory_get_usage();
    memory_reset_peak_usage();

    // The names alone take more than 600 KB.
    $this->assertSame(3000, iterator_count($walker->walkForChanges()));
    $this->assertLessThan($memory + 256 * 1024, memory_get_peak_usage());
  }

  /**
   * Run the command in the process of the test.
   */
  protected function runCommand(string $map, array $arguments): ApplicationTester {
    $this->writeConfig($map);
    $application = new Application('1.2.3');
    $application->setAutoExit(FALSE);

    $tester = new ApplicationTester($application);
    $tester->run(['command' => 'export files', ...$arguments + ['source' => $this->source, '--config' => self::$sut . '/sanitizer.yml']], ['capture_stderr_separately' => TRUE]);

    return $tester;
  }

  /**
   * Write the configuration file.
   */
  protected function writeConfig(string $map, ?string $path = NULL): void {
    File::dump($path ?? self::$sut . '/sanitizer.yml', sprintf('{sanitizer: {profile: site}, profiles: {site: {files: {map: %s}}}}', $map));
  }

  /**
   * Create a map from its lines.
   */
  protected function createMap(string $map): FilesMap {
    $this->writeConfig($map);

    return FilesMap::create((new ProfileLoader())->load(self::$sut . '/sanitizer.yml', NULL));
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
      public function walkForChanges(): \Generator {
        foreach (parent::walkForChanges() as $path) {
          ($this->change)($path);
          yield $path;
        }
      }

    };
  }

  /**
   * Read every file in the source, keyed by its path.
   *
   * @return array<string, string>
   *   The content of the files. The target of a link in place of its content.
   */
  protected function readTree(): array {
    clearstatcache();
    $tree = [];
    $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->source, \FilesystemIterator::SKIP_DOTS));

    foreach ($iterator as $info) {
      if ($info instanceof \SplFileInfo) {
        $path = $info->getPathname();
        $tree[substr($path, strlen($this->source) + 1)] = $info->isLink() ? (string) readlink($path) : (string) file_get_contents($path);
      }
    }

    ksort($tree, SORT_STRING);

    return $tree;
  }

}
