<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration;

use AlexSkrypnyk\File\File;
use AlexSkrypnyk\PhpunitHelpers\Traits\EnvTrait;
use DrevOps\Sanitizer\Application;
use DrevOps\Sanitizer\Command\ExportFilesCommand;
use DrevOps\Sanitizer\Command\FilesCommand;
use DrevOps\Sanitizer\Files\FileCallTrait;
use DrevOps\Sanitizer\Files\FilesCounts;
use DrevOps\Sanitizer\Files\FilesExporter;
use DrevOps\Sanitizer\Files\FilesTarget;
use DrevOps\Sanitizer\Files\FileWalker;
use DrevOps\Sanitizer\Process\CleanupProcess;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Process\Process;

/**
 * Integration test for the "export files" command.
 */
#[CoversClass(CleanupProcess::class)]
#[CoversClass(ExportFilesCommand::class)]
#[CoversClass(FilesCommand::class)]
#[CoversClass(FilesCounts::class)]
#[CoversClass(FilesExporter::class)]
#[CoversClass(FilesTarget::class)]
#[CoversClass(FileWalker::class)]
#[CoversTrait(FileCallTrait::class)]
#[Group('command')]
#[Group('files')]
final class ExportFilesCommandTest extends IntegrationTestCase {

  use EnvTrait;

  protected const array VARIABLES = ['SANITIZER_CONFIG', 'SANITIZER_PROFILE', 'SANITIZER_FILES_EXCLUDE'];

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

    self::envUnsetMultiple(self::VARIABLES);
    $this->source = self::$sut . '/files';
    $this->target = self::$sut . '/copy';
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

    $this->assertSame("Files kept: 6\nFiles replaced with a dummy: 4\nFiles replaced with a file of the project: 1\nFiles left out: 3\nLinks left out: 2\nSockets, pipes and devices left out: 0\n", $tester->getErrorOutput());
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
  public function testRefusedTarget(?string $target, string $expected_error): void {
    File::dump($this->source . '/a.txt', 'real-secret');
    File::dump($this->source . '/private/b.txt', 'real-secret');
    File::mkdir($this->source . '/empty');
    File::dump(self::$sut . '/full/.hidden', 'existing');
    File::dump(self::$sut . '/file', 'existing');
    symlink($this->source . '/empty', self::$sut . '/link-to-source');
    symlink(self::$sut . '/missing', self::$sut . '/broken-link');
    $before = $this->readTree(self::$sut);

    $tester = $this->runCommand("{'**': keep}", ['directory' => $target === NULL || $target === '' || str_contains($target, '://') ? $target : self::$sut . '/' . $target]);

    $this->assertStringContainsString($expected_error, $tester->getErrorOutput());
    $this->assertSame(Command::INVALID, $tester->getStatusCode());
    $after = $this->readTree(self::$sut);
    unset($after['sanitizer.yml']);
    $this->assertSame($before, $after);
    $this->assertDirectoryDoesNotExist($this->source . '/new');
    $this->assertDirectoryDoesNotExist(self::$sut . '/missing');
  }

  public static function dataProviderRefusedTarget(): \Iterator {
    yield 'not set' => [NULL, 'No target directory is set.'];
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
    $process = new Process([PHP_BINARY, self::$root . '/bin/sanitizer', 'export', 'files', '--config=' . self::$sut . '/sanitizer.yml', $this->source, $this->target]);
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

  /**
   * Run the command in the process of the test.
   */
  protected function runCommand(string $map, array $arguments = [], string $settings = ''): ApplicationTester {
    $this->writeConfig($map, $settings);
    $application = new Application('1.2.3');
    $application->setAutoExit(FALSE);

    $tester = new ApplicationTester($application);
    $input = $arguments + ['source' => $this->source, 'directory' => $this->target];
    $tester->run(['command' => 'export files', '--config' => self::$sut . '/sanitizer.yml', ...array_filter($input, is_string(...))], ['capture_stderr_separately' => TRUE]);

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
