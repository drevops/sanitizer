<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration;

use AlexSkrypnyk\File\File;
use AlexSkrypnyk\PhpunitHelpers\Traits\EnvTrait;
use DrevOps\Sanitizer\Application;
use DrevOps\Sanitizer\Command\ExportFilesCommand;
use DrevOps\Sanitizer\Command\FilesCommand;
use DrevOps\Sanitizer\Dummy\DummyCache;
use DrevOps\Sanitizer\Files\FileCallTrait;
use DrevOps\Sanitizer\Files\FilesCounts;
use DrevOps\Sanitizer\Files\FilesExporter;
use DrevOps\Sanitizer\Files\FilesTarget;
use DrevOps\Sanitizer\Files\FileWalker;
use DrevOps\Sanitizer\Files\TarTarget;
use DrevOps\Sanitizer\Process\CleanupProcess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Integration test for the "export files" command.
 */
#[CoversClass(CleanupProcess::class)]
#[CoversClass(DummyCache::class)]
#[CoversClass(ExportFilesCommand::class)]
#[CoversClass(FilesCommand::class)]
#[CoversClass(FilesCounts::class)]
#[CoversClass(FilesExporter::class)]
#[CoversClass(FilesTarget::class)]
#[CoversClass(FileWalker::class)]
#[CoversClass(TarTarget::class)]
#[CoversTrait(FileCallTrait::class)]
#[Group('command')]
#[Group('files')]
final class ExportFilesCommandTest extends IntegrationTestCase {

  use EnvTrait;

  protected const array VARIABLES = ['SANITIZER_CONFIG', 'SANITIZER_PROFILE', 'SANITIZER_FILES_EXCLUDE', 'SANITIZER_CACHE_DIR', 'SANITIZER_FILES_IN_PLACE'];

  /**
   * The directory to copy.
   */
  protected string $source;

  /**
   * The directory to write to.
   */
  protected string $target;

  /**
   * The directory of the cache.
   */
  protected string $cache;

  protected function setUp(): void {
    parent::setUp();

    self::envUnsetMultiple(self::VARIABLES);
    $this->source = self::$sut . '/files';
    $this->target = self::$sut . '/copy';
    $this->cache = self::$sut . '/cache';
    self::envSet('SANITIZER_CACHE_DIR', $this->cache);
    File::mkdir($this->source);
  }

  protected function tearDown(): void {
    foreach (['a.txt', 'locked'] as $name) {
      if (file_exists($this->source . '/' . $name)) {
        chmod($this->source . '/' . $name, 0755);
      }
    }

    self::envUnsetMultiple(self::VARIABLES);

    parent::tearDown();
  }

  #[DataProvider('dataProviderExport')]
  public function testExport(bool $exists): void {
    $real_names = ['.htaccess', '0', 'große Datei.txt', 'keep/deep/er/big.bin', 'keep/empty.txt', "line\nbreak.txt", 'private/report.txt', 'private/text.html', 'forms/leave.pdf', 'forms/leave.txt', 'styles/unknown.xyz', 'tmp/a.txt', 'tmp/deep/b.txt', 'logs/c.txt'];

    foreach ($real_names as $name) {
      File::dump($this->source . '/' . $name, 'real-secret ' . $name);
    }

    // More than 2 chunks.
    File::dump($this->source . '/keep/deep/er/big.bin', random_bytes(2_500_000));
    File::dump($this->source . '/keep/empty.txt', '');
    File::dump(self::$sut . '/outside/secret.txt', 'real-secret');
    symlink(self::$sut . '/outside/secret.txt', $this->source . '/link.txt');
    symlink(self::$sut . '/outside', $this->source . '/keep/link');
    File::dump(self::$sut . '/dummies/form.pdf', 'The form of the project');
    $before = $this->readTree($this->source);

    if ($exists) {
      File::mkdir($this->target);
    }

    $map = "{'0': keep, 'große Datei.txt': keep, 'keep/**': keep, '*break.txt': keep, .htaccess: keep, '**/*.html': {dummy: A page.}, 'forms/**': {file: dummies/form.pdf}, 'tmp/**': exclude}";
    $tester = $this->runCommand($map, ['--exclude' => 'logs/**'], 'dummy: {text: The default.}');

    $this->assertSame("Files kept: 6\nFiles replaced with a dummy: 4\nFiles replaced with a file of the project: 1\nFiles left out: 3\nLinks left out: 2\nSockets, pipes and devices left out: 0\nKept files with more than 1 name (hard links): 0\n", $tester->getErrorOutput());
    $this->assertSame('', $tester->getDisplay());
    $this->assertSame(Command::SUCCESS, $tester->getStatusCode());

    $copy = $this->readTree($this->target);
    $this->assertStringContainsString('A page.', $copy['private/text.html']);
    unset($copy['private/text.html']);
    $kept = array_intersect_key($before, array_flip(['.htaccess', '0', 'große Datei.txt', 'keep/deep/er/big.bin', 'keep/empty.txt', "line\nbreak.txt"]));
    $expected = $kept + [
      'forms/leave.pdf' => 'The form of the project',
      'forms/leave.txt' => "The default.\n",
      'private/report.txt' => "The default.\n",
      'styles/unknown.xyz' => '',
    ];
    ksort($expected, SORT_STRING);
    $this->assertSame(array_map(trim(...), $expected), array_map(trim(...), $copy));
    $this->assertDirectoryDoesNotExist($this->target . '/tmp');
    $this->assertSame($before, $this->readTree($this->source));
  }

  public static function dataProviderExport(): \Iterator {
    yield 'new directory' => [FALSE];
    yield 'empty directory' => [TRUE];
  }

  public function testFilesWithMoreNames(): void {
    foreach (['a.txt', 'b.txt', 'c.txt', 'd.txt'] as $name) {
      File::dump($this->source . '/' . $name, 'content of ' . $name);
      link($this->source . '/' . $name, self::$sut . '/' . $name);
    }

    File::dump($this->source . '/e.txt', 'content of e.txt');
    $warning = "Warning: 2 of the kept files have more than 1 name (hard links). The other name can be outside the source, so check that you can share their content.\n";
    $count = "\nKept files with more than 1 name (hard links): 2\n";
    $map = "{'**': keep, c.txt: dummy, d.txt: exclude}";

    $tester = $this->runCommand($map);

    $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
    $this->assertStringStartsWith($warning . "Files kept: 3\n", $tester->getErrorOutput());
    $this->assertStringEndsWith($count, $tester->getErrorOutput());
    $this->assertSame(['a.txt' => 'content of a.txt', 'b.txt' => 'content of b.txt', 'c.txt' => "This is a dummy file.\n", 'e.txt' => 'content of e.txt'], $this->readTree($this->target));

    $process = $this->startArchive($map);
    $this->assertSame(Command::SUCCESS, $process->wait());
    $this->assertStringStartsWith($warning, $process->getErrorOutput());
    $this->assertStringContainsString($count, $process->getErrorOutput());
    $this->assertStringContainsString('content of a.txt', $process->getOutput());

    $quiet = $this->runCommand($map, ['directory' => self::$sut . '/quiet', '--quiet' => TRUE]);
    $this->assertSame('', $quiet->getErrorOutput());
  }

  public function testEmptySource(): void {
    $tester = $this->runCommand('{}');

    $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
    $this->assertSame([], $this->readTree($this->target));
    $this->assertDirectoryExists($this->target);
  }

  public function testPermissions(): void {
    File::dump($this->source . '/private/a.txt', 'a');
    File::dump($this->source . '/private/b.txt', 'b');
    File::dump($this->source . '/open/c.txt', 'c');
    chmod($this->source . '/private/a.txt', 0600);
    chmod($this->source . '/private/b.txt', 0440);
    chmod($this->source . '/open/c.txt', 0777);
    chmod($this->source . '/private', 0700);
    chmod($this->source . '/open', 0777);
    $umask = umask(0022);

    try {
      $tester = $this->runCommand("{'**': keep, '**/b.txt': dummy}");
      $this->assertSame(0022, umask());
    }
    finally {
      umask($umask);
    }

    $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
    $expected = ['' => 0755, '/private' => 0700, '/private/a.txt' => 0600, '/private/b.txt' => 0440, '/open' => 0755, '/open/c.txt' => 0755];

    foreach ($expected as $path => $permissions) {
      $this->assertSame(decoct($permissions), decoct((int) fileperms($this->target . $path) & 0777), $path);
    }
  }

  public function testSourceAndTargetAreLinks(): void {
    File::dump($this->source . '/a.txt', 'a');
    File::mkdir($this->target);
    symlink($this->source, self::$sut . '/source-link');
    symlink($this->target, self::$sut . '/target-link');

    $tester = $this->runCommand("{'**': keep}", ['source' => self::$sut . '/source-link', 'directory' => self::$sut . '/target-link/']);

    $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
    $this->assertStringStartsWith("Files kept: 1\n", $tester->getErrorOutput());
    $this->assertSame(['a.txt' => 'a'], $this->readTree($this->target));
    $this->assertTrue(is_link(self::$sut . '/target-link'));
  }

  #[DataProvider('dataProviderRefusedTarget')]
  public function testRefusedTarget(string $target, string $expected_error): void {
    File::dump($this->source . '/a.txt', 'real-secret');
    File::dump($this->source . '/private/b.txt', 'real-secret');
    File::mkdir($this->source . '/empty');
    File::dump(self::$sut . '/full/.hidden', 'existing');
    File::dump(self::$sut . '/file', 'existing');
    symlink($this->source . '/empty', self::$sut . '/link-to-source');
    symlink(self::$sut . '/missing', self::$sut . '/broken-link');
    $before = $this->readTree(self::$sut);

    $tester = $this->runCommand("{'**': keep}", ['directory' => $target === '' || str_contains($target, '://') ? $target : self::$sut . '/' . $target]);

    $this->assertStringContainsString($expected_error, $tester->getErrorOutput());
    $this->assertSame(Command::INVALID, $tester->getStatusCode());
    $after = $this->readTree(self::$sut);
    unset($after['sanitizer.yml']);
    $this->assertSame($before, $after);
    $this->assertDirectoryDoesNotExist($this->source . '/new');
    $this->assertDirectoryDoesNotExist(self::$sut . '/missing');
  }

  public static function dataProviderRefusedTarget(): \Iterator {
    yield 'empty' => ['', 'The path to the target directory is empty.'];
    yield 'URL' => ['ftp://example.com/files', 'is a URL, not a path.'];
    yield 'file' => ['file', 'is not a directory.'];
    yield 'broken link' => ['broken-link', 'is not a directory.'];
    yield 'directory with a hidden file' => ['full', 'is not empty.'];
    yield 'missing parent' => ['missing/copy', 'the directory above it does not exist.'];
    yield 'source' => ['files', 'is inside the source.'];
    yield 'new directory in the source' => ['files/new', 'is inside the source.'];
    yield 'empty directory in the source' => ['files/empty', 'is inside the source.'];
    yield 'below the source' => ['files/private/new', 'is inside the source.'];
    yield 'other path to the source' => ['full/../files/new', 'is inside the source.'];
    yield 'link into the source' => ['link-to-source', 'is inside the source.'];
  }

  public function testTargetWithNameOfSourceAsPrefix(): void {
    File::dump($this->source . '/a.txt', 'a');

    $tester = $this->runCommand("{'**': keep}", ['directory' => $this->source . '-copy']);

    $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
    $this->assertSame(['a.txt' => 'a'], $this->readTree($this->source . '-copy'));
  }

  public function testMissingSource(): void {
    $tester = $this->runCommand('{}', ['source' => self::$sut . '/missing']);

    $this->assertStringContainsString('is not a directory or cannot be read.', $tester->getErrorOutput());
    $this->assertSame(Command::FAILURE, $tester->getStatusCode());
    $this->assertDirectoryDoesNotExist($this->target);
  }

  #[DataProvider('dataProviderFailure')]
  public function testFailure(string $locked, bool $exists, string $expected_error): void {
    if (posix_geteuid() === 0) {
      $this->markTestSkipped('The root user can read every file.');
    }

    for ($i = 0; $i < 20; $i++) {
      File::dump($this->source . sprintf('/%d/%d.txt', $i, $i), 'real-secret');
    }

    File::dump($this->source . '/a.txt', 'real-secret');
    File::dump($this->source . '/locked/b.txt', 'real-secret');
    chmod($this->source . '/' . $locked, 0000);

    if ($exists) {
      File::mkdir($this->target);
    }

    $tester = $this->runCommand("{'**': keep}");

    $this->assertStringContainsString($expected_error, $tester->getErrorOutput());
    $this->assertStringNotContainsString('Files kept', $tester->getErrorOutput());
    $this->assertStringNotContainsString('real-secret', $tester->getErrorOutput());
    $this->assertSame(Command::FAILURE, $tester->getStatusCode());
    $this->assertSame($exists, is_dir($this->target));
    $this->assertSame([], $exists ? $this->readTree($this->target) : []);
  }

  public static function dataProviderFailure(): \Iterator {
    yield 'file, new target' => ['a.txt', FALSE, '/files/a.txt" cannot be read.'];
    yield 'file, empty target' => ['a.txt', TRUE, '/files/a.txt" cannot be read.'];
    yield 'directory, new target' => ['locked', FALSE, '/files/locked" cannot be read.'];
    yield 'directory, empty target' => ['locked', TRUE, '/files/locked" cannot be read.'];
  }

  public function testUnwritableParent(): void {
    if (posix_geteuid() === 0) {
      $this->markTestSkipped('The root user can write to every directory.');
    }

    $parent = File::mkdir(self::$sut . '/parent');
    chmod($parent, 0555);

    try {
      $tester = $this->runCommand('{}', ['directory' => $parent . '/copy']);
    }
    finally {
      chmod($parent, 0755);
    }

    $this->assertStringContainsString('/parent/copy": Permission denied.', $tester->getErrorOutput());
    $this->assertSame(Command::FAILURE, $tester->getStatusCode());
    $this->assertDirectoryDoesNotExist($parent . '/copy');
  }

  #[DataProvider('dataProviderCacheDirectory')]
  public function testCacheDirectory(array $arguments, string $expected): void {
    File::dump($this->source . '/a.txt', 'real-secret');
    self::envSet('SANITIZER_CACHE_DIR', self::$sut . '/from-variable');

    $tester = $this->runCommand('{}', array_map(static fn(string $path): string => self::$sut . '/' . $path, $arguments));

    $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
    $this->assertCount(1, glob(self::$sut . '/*/dummy-*') ?: []);
    $this->assertCount(1, glob(self::$sut . '/' . $expected . '/dummy-*') ?: []);
  }

  public static function dataProviderCacheDirectory(): \Iterator {
    yield 'variable' => [[], 'from-variable'];
    yield 'option' => [['--cache-dir' => 'from-option'], 'from-option'];
  }

  #[DataProvider('dataProviderRefusedCache')]
  public function testRefusedCache(string $cache, bool $exists, string $expected_error): void {
    File::dump($this->source . '/a.txt', 'real-secret');

    if ($exists) {
      File::mkdir($this->target);
    }

    $before = $this->readTree($this->source);
    $tester = $this->runCommand('{}', ['--cache-dir' => str_starts_with($cache, '/') ? self::$sut . $cache : $cache]);

    $this->assertStringContainsString($expected_error, $tester->getErrorOutput());
    $this->assertSame(Command::INVALID, $tester->getStatusCode());
    $this->assertSame($before, $this->readTree($this->source));
    $this->assertSame($exists, is_dir($this->target));
    $this->assertSame([], $exists ? $this->readTree($this->target) : []);
  }

  public static function dataProviderRefusedCache(): \Iterator {
    yield 'empty' => ['', FALSE, 'The "--cache-dir" option is empty.'];
    yield 'URL' => ['ftp://example.com/cache', FALSE, 'is a URL, not a path.'];
    yield 'source' => ['/files', FALSE, 'is inside the source or the target.'];
    yield 'new directory in the source' => ['/files/deep/cache', FALSE, 'is inside the source or the target.'];
    yield 'new target' => ['/copy', FALSE, 'is inside the source or the target.'];
    yield 'directory in a new target' => ['/copy/cache', FALSE, 'is inside the source or the target.'];
    yield 'empty target' => ['/copy', TRUE, 'is inside the source or the target.'];
  }

  public function testArchiveUsesCache(): void {
    File::dump($this->source . '/a.txt', 'real-secret');
    File::dump($this->source . '/b.txt', 'real-secret');
    $archives = [];

    foreach (['first', 'second'] as $run) {
      $process = $this->startArchive('{}');
      $process->wait();
      $this->assertSame(0, $process->getExitCode(), $process->getErrorOutput());
      $this->assertStringStartsWith('Files kept: 0', $process->getErrorOutput());
      // The time of the entries can differ.
      $archives[$run] = substr_count($process->getOutput(), "This is a dummy file.\n");
      $this->assertCount(1, glob($this->cache . '/dummy-*') ?: []);
    }

    $this->assertSame(['first' => 2, 'second' => 2], $archives);

    $this->cache = $this->source . '/cache';
    $process = $this->startArchive('{}');
    $process->wait();
    $this->assertSame(Command::INVALID, $process->getExitCode());
    $this->assertSame('', $process->getOutput());
    $this->assertStringContainsString('is inside the source or the target.', $process->getErrorOutput());
  }

  public function testUnusableCache(): void {
    File::dump($this->source . '/a.txt', 'real-secret');
    File::dump($this->cache, 'a file');

    $tester = $this->runCommand('{}');

    $this->assertStringStartsWith('Warning: Dummy files were not saved for later runs. Cannot write to the cache directory "' . $this->cache . '": File exists.', $tester->getErrorOutput());
    $this->assertStringContainsString("Files replaced with a dummy: 1\n", $tester->getErrorOutput());
    $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
    $this->assertSame(['a.txt' => "This is a dummy file.\n"], $this->readTree($this->target));
  }

  public function testConcurrentRunsShareCache(): void {
    foreach (['txt', 'csv', 'pdf', 'docx', 'xlsx', 'odt', 'zip', 'tar.gz', 'svg', 'mp3'] as $extension) {
      for ($i = 0; $i < 10; $i++) {
        File::dump($this->source . '/' . $i . '.' . $extension, sprintf('<svg width="%d" height="5"/>', $i + 1));
      }
    }

    $this->writeConfig('{}');
    $processes = [];

    for ($i = 0; $i < 4; $i++) {
      $processes[$i] = new Process([PHP_BINARY, self::$root . '/bin/sanitizer', 'export', 'files', '--config=' . self::$sut . '/sanitizer.yml', '--cache-dir=' . $this->cache, $this->source, $this->target . $i]);
      $processes[$i]->start();
    }

    foreach ($processes as $process) {
      $process->wait();
      $this->assertStringStartsWith('Files kept: 0', $process->getErrorOutput());
      $this->assertSame(0, $process->getExitCode());
    }

    // This run has no cache to use.
    File::dump(self::$sut . '/file', '');
    $this->runCommand('{}', ['--cache-dir' => self::$sut . '/file']);
    $expected = $this->readTree($this->target);
    $this->assertCount(100, $expected);

    for ($i = 0; $i < 4; $i++) {
      $this->assertSame($expected, $this->readTree($this->target . $i));
    }

    // 1 entry for each type, and 10 drawings of different sizes.
    $this->assertCount(18, glob($this->cache . '/dummy-*') ?: []);
    $this->assertSame([], glob($this->cache . '/.sanitizer-*') ?: []);
  }

  #[DataProvider('dataProviderInterrupted')]
  public function testInterrupted(int $signal, bool $exists): void {
    // The file takes no space, but copying all of it takes many seconds.
    $file = fopen($this->source . '/a.bin', 'wb');
    $this->assertIsResource($file);
    ftruncate($file, 20 * 1024 ** 3);
    fclose($file);

    if ($exists) {
      File::mkdir($this->target);
    }

    $this->writeConfig("{'**': keep}");
    $process = new Process([PHP_BINARY, self::$root . '/bin/sanitizer', 'export', 'files', '--config=' . self::$sut . '/sanitizer.yml', '--cache-dir=' . $this->cache, $this->source, $this->target]);
    $process->start();
    $is_copying = $this->waitFor(fn(): bool => is_file($this->target . '/a.bin'));
    $markers = glob($this->target . '/.sanitizer-*.tmp') ?: [];
    $process->signal($signal);
    $process->wait();

    $this->assertTrue($is_copying, $process->getErrorOutput());
    $this->assertCount(1, $markers);
    $this->assertSame($signal, $process->getTermSignal());
    // The cleanup process can end after the app.
    $this->assertTrue($this->waitFor(fn(): bool => $exists ? $this->readTree($this->target) === [] : !file_exists($this->target)));
    $this->assertSame($exists, is_dir($this->target));
    $this->assertSame(20 * 1024 ** 3, filesize($this->source . '/a.bin'));
  }

  public static function dataProviderInterrupted(): \Iterator {
    yield 'SIGINT, new target' => [2, FALSE];
    yield 'SIGINT, empty target' => [2, TRUE];
    yield 'SIGKILL, new target' => [9, FALSE];
    yield 'SIGKILL, empty target' => [9, TRUE];
  }

  public function testArchiveWithGnuTar(): void {
    // On macOS, "tar" is BSD tar.
    $this->assertArchiveMatchesDirectory(PHP_OS_FAMILY === 'Darwin' ? 'gtar' : 'tar');
  }

  #[Group('parser')]
  public function testArchiveWithBsdTar(): void {
    $this->assertArchiveMatchesDirectory('bsdtar');
  }

  /**
   * Assert that an unpacked archive is the same as a directory export.
   */
  protected function assertArchiveMatchesDirectory(string $program): void {
    if ((new ExecutableFinder())->find($program) === NULL) {
      $this->markTestSkipped(sprintf('The "%s" command is not installed.', $program));
    }

    $names = [
      '.htaccess',
      '0',
      '-dash.txt',
      'große Datei.txt',
      "line\nbreak.txt",
      'back\\slash.txt',
      'private/report.pdf',
      'private/deep/er/text.txt',
      'private/z.txt',
      str_repeat('a', 100),
      str_repeat('b', 101),
      // The path is longer than the 255 bytes of the oldest tar format.
      str_repeat(str_repeat('long', 30) . '/', 4) . 'ünï.txt',
      str_repeat('日', 40) . '/' . str_repeat('本', 40) . '.txt',
      'tmp/a.txt',
    ];

    foreach ($names as $name) {
      File::dump($this->source . '/' . $name, 'content of ' . $name);
    }

    File::dump($this->source . '/empty.txt', '');
    File::dump($this->source . '/block.bin', random_bytes(512));
    File::dump($this->source . '/big.bin', random_bytes(2_500_000));
    File::mkdir($this->source . '/empty');
    symlink($this->source . '/0', $this->source . '/link');
    chmod($this->source . '/0', 0600);
    chmod($this->source . '/-dash.txt', 0777);
    chmod($this->source . '/private/z.txt', 0440);
    chmod($this->source . '/private/deep', 0777);
    chmod($this->source . '/private', 0500);

    try {
      $tester = $this->runCommand("{'**': keep, '*.pdf': dummy, '**/*.pdf': dummy, 'tmp/**': exclude}");
      $process = $this->startArchive();
      $process->wait();
    }
    finally {
      chmod($this->source . '/private', 0700);
    }

    $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
    $this->assertSame(Command::SUCCESS, $process->getExitCode(), $process->getErrorOutput());
    $this->assertSame($tester->getErrorOutput() . "Files that got shorter during the run, filled with zero bytes: 0\n", $process->getErrorOutput());

    $archive = $process->getOutput();
    $this->assertStringEndsWith(str_repeat("\0", 1024), $archive);
    $this->assertSame(0, strlen($archive) % 512);
    $this->assertStringNotContainsString('content of private/report.pdf', $archive);

    $unpacked = File::mkdir(self::$sut . '/unpacked');
    $unpack = new Process([$program, '-xf', '-', '-C', $unpacked], input: $archive);
    // The names have to survive without a locale.
    $unpack->setEnv(['LC_ALL' => 'C']);
    $unpack->run();

    $this->assertSame('', $unpack->getErrorOutput());
    $this->assertSame(0, $unpack->getExitCode());
    $this->assertCount(16, $this->readTree($unpacked));
    $this->assertSame($this->readTree($this->target), $this->readTree($unpacked));
    $this->assertSame($this->readPermissions($this->target), $this->readPermissions($unpacked));
  }

  public function testArchiveOfEmptySource(): void {
    $process = $this->startArchive('{}');

    $this->assertSame(Command::SUCCESS, $process->wait());
    $this->assertSame(str_repeat("\0", 1024), $process->getOutput());
  }

  #[DataProvider('dataProviderFailedArchive')]
  public function testFailedArchive(string $locked): void {
    if (posix_geteuid() === 0) {
      $this->markTestSkipped('The root user can read every file.');
    }

    File::dump($this->source . '/b.txt', 'b');
    File::dump($this->source . '/a.txt', 'real-secret');
    File::dump($this->source . '/locked/c.txt', 'real-secret');
    chmod($this->source . '/' . $locked, 0000);

    $process = $this->startArchive();

    $this->assertSame(Command::FAILURE, $process->wait());
    $this->assertStringContainsString(sprintf('/files/%s" cannot be read.', $locked), $process->getErrorOutput());
    $this->assertStringNotContainsString('Files kept', $process->getErrorOutput());
    $this->assertStringEndsNotWith(str_repeat("\0", 1024), $process->getOutput());
  }

  public static function dataProviderFailedArchive(): \Iterator {
    yield 'file' => ['a.txt'];
    yield 'directory' => ['locked'];
  }

  #[DataProvider('dataProviderRefusedArchive')]
  public function testRefusedArchive(string $source, string $map, int $expected_code): void {
    $process = $this->startArchive($map, self::$sut . '/' . $source);

    $this->assertSame($expected_code, $process->wait());
    $this->assertNotSame('', $process->getErrorOutput());
    $this->assertSame('', $process->getOutput());
  }

  public static function dataProviderRefusedArchive(): \Iterator {
    yield 'missing source' => ['missing', '{}', Command::FAILURE];
    yield 'wrong rule' => ['files', "{'a.txt': wrong}", Command::INVALID];
  }

  public function testArchiveToClosedPipe(): void {
    File::dump($this->source . '/a.bin', random_bytes(2_500_000));
    $this->writeConfig("{'**': keep}");

    $process = Process::fromShellCommandline('{ "$PHP" "$APP" export files --config="$CONFIG" --cache-dir="$CACHE" "$SOURCE"; echo "Exit code: $?" >&2; } | head -c 1', self::$sut, [
      'PHP' => PHP_BINARY,
      'APP' => self::$root . '/bin/sanitizer',
      'CONFIG' => self::$sut . '/sanitizer.yml',
      'CACHE' => $this->cache,
      'SOURCE' => $this->source,
    ]);
    $process->run();

    $this->assertStringContainsString('Cannot write the archive', $process->getErrorOutput());
    $this->assertStringContainsString('Exit code: 1', $process->getErrorOutput());
  }

  public function testArchiveToTerminal(): void {
    if (!Process::isPtySupported()) {
      $this->markTestSkipped('This system has no pseudo terminals.');
    }

    File::dump($this->source . '/a.txt', 'real-secret');
    $this->writeConfig("{'**': keep}");

    // Only standard output is a terminal, so the error is read from a pipe.
    $process = proc_open($this->getArchiveCommand($this->source), [['file', '/dev/null', 'r'], ['pty'], ['pipe', 'w']], $pipes);
    $this->assertIsResource($process);
    $error = (string) stream_get_contents($pipes[2]);
    $output = (string) @stream_get_contents($pipes[1]);

    $this->assertSame(Command::INVALID, proc_close($process));
    $this->assertStringContainsString('Standard output is a terminal', $error);
    $this->assertSame('', $output);
  }

  /**
   * Start an export to standard output as a separate process.
   *
   * @param string|null $map
   *   The files rules. Without them, the configuration file stays as it is.
   * @param string|null $source
   *   The directory to export, if it isn't the source of the test.
   */
  protected function startArchive(?string $map = NULL, ?string $source = NULL): Process {
    if ($map !== NULL || !file_exists(self::$sut . '/sanitizer.yml')) {
      $this->writeConfig($map ?? "{'**': keep}");
    }

    $process = new Process($this->getArchiveCommand($source ?? $this->source));
    $process->start();

    return $process;
  }

  /**
   * Get the command that exports a directory to standard output.
   *
   * @return list<string>
   *   The program and its arguments.
   */
  protected function getArchiveCommand(string $source): array {
    // A variable that a test sets does not reach the process.
    return [PHP_BINARY, self::$root . '/bin/sanitizer', 'export', 'files', '--config=' . self::$sut . '/sanitizer.yml', '--cache-dir=' . $this->cache, $source];
  }

  /**
   * Read the permissions of every file and directory, keyed by the path.
   *
   * @return array<string, string>
   *   The permissions as octal numbers.
   */
  protected function readPermissions(string $directory): array {
    clearstatcache();
    $permissions = [];
    $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);

    foreach ($iterator as $info) {
      if ($info instanceof \SplFileInfo) {
        $permissions[substr($info->getPathname(), strlen($directory) + 1)] = decoct($info->getPerms() & 07777);
      }
    }

    ksort($permissions, SORT_STRING);

    return $permissions;
  }

  /**
   * Run the command in the process of the test.
   */
  protected function runCommand(string $map, array $arguments = [], string $settings = ''): ApplicationTester {
    $this->writeConfig($map, $settings);
    $application = new Application('1.2.3');
    $application->setAutoExit(FALSE);

    $tester = new ApplicationTester($application);
    $input = $arguments + ['source' => $this->source, 'directory' => $this->target];
    $tester->run(['command' => 'export files', '--config' => self::$sut . '/sanitizer.yml', ...array_filter($input, static fn(mixed $value): bool => $value !== NULL)], ['capture_stderr_separately' => TRUE]);

    return $tester;
  }

  /**
   * Write the configuration file.
   */
  protected function writeConfig(string $map, string $settings = ''): void {
    File::dump(self::$sut . '/sanitizer.yml', sprintf('{sanitizer: {profile: site}, profiles: {site: {files: {map: %s%s}}}}', $map, $settings === '' ? '' : ', ' . $settings));
  }

  /**
   * Read every file in a directory, keyed by its path.
   *
   * @return array<string, string>
   *   The content of the files. The target of a link in place of its content.
   */
  protected function readTree(string $directory): array {
    clearstatcache();
    $tree = [];
    $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));

    foreach ($iterator as $info) {
      if ($info instanceof \SplFileInfo) {
        $path = $info->getPathname();
        $tree[substr($path, strlen($directory) + 1)] = $info->isLink() ? (string) readlink($path) : (string) file_get_contents($path);
      }
    }

    ksort($tree, SORT_STRING);

    return $tree;
  }

  /**
   * Wait up to 10 seconds until a check passes.
   */
  protected function waitFor(\Closure $check): bool {
    for ($i = 0; $i < 1000; $i++) {
      clearstatcache();

      if ($check()) {
        return TRUE;
      }

      usleep(10000);
    }

    return FALSE;
  }

}
