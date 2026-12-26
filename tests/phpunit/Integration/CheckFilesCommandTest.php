<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration;

use AlexSkrypnyk\File\File;
use AlexSkrypnyk\PhpunitHelpers\Traits\EnvTrait;
use DrevOps\Sanitizer\Application;
use DrevOps\Sanitizer\Command\CheckFilesCommand;
use DrevOps\Sanitizer\Config\ProfileLoader;
use DrevOps\Sanitizer\Files\FilesMap;
use DrevOps\Sanitizer\Files\FileWalker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\StreamOutput;
use Symfony\Component\Console\Tester\ApplicationTester;

/**
 * Integration test for the "check files" command.
 */
#[CoversClass(CheckFilesCommand::class)]
#[CoversClass(FilesMap::class)]
#[Group('command')]
#[Group('files')]
final class CheckFilesCommandTest extends IntegrationTestCase {

  use EnvTrait;

  protected const array VARIABLES = ['SANITIZER_CONFIG', 'SANITIZER_PROFILE', 'SANITIZER_FILES_EXCLUDE'];

  /**
   * The files section of the example in section 5 of the specification.
   */
  protected const string SPEC_FILES = <<<'YAML'
    {
      dummy: {text: 'S3cret text'},
      map: {
        'logo.svg': keep,
        'icons/**': keep,
        '**/*.pdf': dummy,
        '**/*.html': {dummy: 'S3cret page'},
        'forms/*.pdf': {file: dummies/S3cret.pdf},
        '/invoice-\d+/i': dummy,
        'tmp/**': exclude
      }
    }
    YAML;

  protected const array SPEC_PATHS = [
    'forms/2024/leave.pdf',
    'forms/Invoice-12.pdf',
    'forms/leave.pdf',
    'icons/guide.pdf',
    'icons/social/x.svg',
    'logo.svg',
    'pages/about.html',
    'tmp/import/users.csv',
    'uploads/logo.svg',
  ];

  protected function setUp(): void {
    parent::setUp();

    self::envUnsetMultiple(self::VARIABLES);
    File::mkdir(self::$sut . '/files');
    File::dump(self::$sut . '/dummies/S3cret.pdf', 'form');
  }

  protected function tearDown(): void {
    self::envUnsetMultiple(self::VARIABLES);

    if (is_dir(self::$sut . '/files/locked')) {
      chmod(self::$sut . '/files/locked', 0755);
    }

    parent::tearDown();
  }

  #[DataProvider('dataProviderCheck')]
  public function testCheck(string $profile, array $paths, array $arguments, array $expected_files, array $expected_totals): void {
    $this->createFiles($paths);

    $tester = $this->runCommand($profile, $arguments);

    $this->assertSame('', $tester->getErrorOutput());
    $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
    [$files, $totals] = $this->parseDisplay($tester);
    $this->assertSame($expected_files, $files);
    $this->assertSame($expected_totals, $totals);
  }

  public static function dataProviderCheck(): \Iterator {
    yield 'example of the specification' => [
      'files: ' . self::SPEC_FILES,
      self::SPEC_PATHS,
      [],
      [
        "dummy\tforms/2024/leave.pdf\t**/*.pdf",
        "dummy\tforms/Invoice-12.pdf\t/invoice-\d+/i",
        "dummy\ticons/guide.pdf\t**/*.pdf",
        "dummy\tpages/about.html\t**/*.html",
        "dummy\tuploads/logo.svg\t(no line)",
        "exclude\ttmp/import/users.csv\ttmp/**",
        "file\tforms/leave.pdf\tforms/*.pdf",
        "keep\ticons/social/x.svg\ticons/**",
        "keep\tlogo.svg\tlogo.svg",
      ],
      self::createTotals(2, 5, 1, 1, []),
    ];

    yield 'lines and options without a file' => [
      "files: {map: {'**': keep, 'lgoo.svg': keep, 20: dummy, '/^x+/': keep}}",
      ['logo.svg', 'tmp/a.txt'],
      ['--exclude' => 'tmp/**,cahce/**'],
      ["exclude\ttmp/a.txt\t--exclude=tmp/**", "keep\tlogo.svg\t**"],
      self::createTotals(1, 0, 0, 1, ['--exclude=cahce/**', '/^x+/', '20', 'lgoo.svg']),
    ];

    yield 'lines that match a file but never decide' => [
      "files: {map: {'a.txt': keep, '*.txt': dummy, 'b.txt': keep}}",
      ['a.txt', 'b.txt'],
      ['--exclude' => 'b.txt'],
      ["dummy\ta.txt\t*.txt", "exclude\tb.txt\t--exclude=b.txt"],
      self::createTotals(0, 1, 0, 1, []),
    ];

    yield 'preset' => [
      'preset: drupal, files: {map: {}}',
      ['.htaccess', 'css/css_1.css'],
      [],
      ["exclude\tcss/css_1.css\tcss/css_*", "keep\t.htaccess\t**/.htaccess"],
      self::createTotals(1, 0, 0, 1, ['js/js_*', 'php/**']),
    ];

    yield 'names with control characters and console tags' => [
      'files: {map: {"a\tb": keep}}',
      ["a\tb", "x\nkeep\ty\e[2J", '<error>c</error>', 'back\\slash'],
      [],
      ["dummy\t<error>c</error>\t(no line)", "dummy\tback\\slash\t(no line)", "dummy\tx\\x0Akeep\\x09y\\x1B[2J\t(no line)", "keep\ta\\x09b\ta\\x09b"],
      self::createTotals(1, 3, 0, 0, []),
    ];

    yield 'empty source' => ['files: {map: {a.txt: keep}}', [], [], [], self::createTotals(0, 0, 0, 0, ['a.txt'])];
  }

  /**
   * The export takes its decisions from the same map and walker.
   */
  public function testDecisionsMatchMap(): void {
    $this->createFiles(self::SPEC_PATHS);
    [$files] = $this->parseDisplay($this->runCommand('files: ' . self::SPEC_FILES, ['--exclude' => 'icons/**']));

    $map = FilesMap::create((new ProfileLoader())->load(self::$sut . '/sanitizer.yml', NULL), ['icons/**']);
    $expected = [];

    foreach ((new FileWalker(self::$sut . '/files'))->walk() as $path) {
      $decision = $map->decide($path);
      $expected[] = strtolower($decision->action->name) . "\t" . $path . "\t" . ($decision->rule ?? '(no line)');
    }

    sort($expected, SORT_STRING);
    $this->assertCount(count(self::SPEC_PATHS), $files);
    $this->assertSame($expected, $files);
  }

  public function testLinksAndSpecials(): void {
    $this->createFiles(['a.txt']);
    symlink('a.txt', self::$sut . '/files/link.txt');
    $this->assertTrue(posix_mkfifo(self::$sut . '/files/pipe', 0600));

    [$files, $totals] = $this->parseDisplay($this->runCommand('files: {map: {}}'));

    $this->assertSame(["dummy\ta.txt\t(no line)"], $files);
    $this->assertSame(self::createTotals(0, 1, 0, 0, [], 1, 1), $totals);
  }

  public function testFilesWithMoreNames(): void {
    $this->createFiles(['a.txt', 'b.txt', 'c.txt']);
    link(self::$sut . '/files/a.txt', self::$sut . '/other.txt');
    link(self::$sut . '/files/b.txt', self::$sut . '/files/b2.txt');
    link(self::$sut . '/files/c.txt', self::$sut . '/files/dummy.txt');

    $tester = $this->runCommand("files: {map: {a.txt: keep, 'b*': keep}}");

    $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
    [$files, $totals] = $this->parseDisplay($tester);
    $this->assertCount(5, $files);
    $this->assertSame(self::createTotals(3, 2, 0, 0, [], 0, 0, 3), $totals);
    $this->assertStringStartsWith('Warning: 3 of the kept files have more than 1 name (hard links).', $tester->getErrorOutput());
  }

  public function testValuesAreNotShown(): void {
    $this->createFiles(self::SPEC_PATHS);

    $this->assertStringNotContainsString('S3cret', $this->runCommand('files: ' . self::SPEC_FILES)->getDisplay());
  }

  #[DataProvider('dataProviderError')]
  public function testError(string $map, array $arguments, int $expected_code, string $expected_error): void {
    $this->createFiles(['a.txt']);

    $tester = $this->runCommand(sprintf('files: {map: %s}', $map), $arguments);

    $this->assertSame($expected_code, $tester->getStatusCode());
    $this->assertStringContainsString($expected_error, $tester->getErrorOutput());
    $this->assertSame('', $tester->getDisplay());
  }

  public static function dataProviderError(): \Iterator {
    yield 'wrong action' => ['{a.txt: kep}', [], Command::INVALID, 'The line "a.txt" in the files map is wrong'];
    yield 'wrong option' => ['{}', ['--exclude' => 'tmp/'], Command::INVALID, 'The path pattern "tmp/" is wrong'];
    yield 'missing source' => ['{}', ['source' => 'missing'], Command::FAILURE, 'The source "missing" is not a directory or cannot be read.'];
  }

  public function testLockedDirectory(): void {
    if (posix_geteuid() === 0) {
      $this->markTestSkipped('The root user can read every directory.');
    }

    $this->createFiles(['locked/a.txt']);
    chmod(self::$sut . '/files/locked', 0000);

    $tester = $this->runCommand('files: {map: {}}');

    $this->assertSame(Command::FAILURE, $tester->getStatusCode());
    $this->assertStringContainsString('/files/locked" cannot be read.', $tester->getErrorOutput());
    $this->assertStringNotContainsString('Files kept', $tester->getDisplay());
  }

  public function testProcess(): void {
    $this->createFiles(['a.txt']);
    $this->writeConfig('files: {map: {a.txt: keep}}');
    $arguments = ['check', 'files', self::$sut . '/files', '--config=' . self::$sut . '/sanitizer.yml'];

    $this->runSanitizer($arguments);

    $this->assertProcessSuccessful();
    $this->assertStringStartsWith("keep\ta.txt\ta.txt\n\nFiles kept: 1\n", $this->processGet()->getOutput());
    $this->assertSame('', $this->processGet()->getErrorOutput());

    $this->runSanitizer([...$arguments, '--quiet']);

    $this->assertProcessSuccessful();
    $this->assertSame('', $this->processGet()->getOutput());

    $this->assertCount(1, File::scandir(self::$sut . '/files'));
    $this->assertStringEqualsFile(self::$sut . '/files/a.txt', 'a.txt');
  }

  public function testMemory(): void {
    $this->createFiles(['a.txt']);
    $this->writeConfig("files: {map: {'**': keep}}");
    $application = $this->createApplication();
    $stream = fopen('/dev/null', 'w');
    $this->assertIsResource($stream);
    $output = new StreamOutput($stream);
    $input = ['command' => 'check files', '--config' => self::$sut . '/sanitizer.yml', 'source' => self::$sut . '/files'];

    // The first run loads the classes.
    $this->assertSame(Command::SUCCESS, $application->run(new ArrayInput($input), $output));

    for ($i = 0; $i < 5000; $i++) {
      File::dump(self::$sut . '/files/' . str_repeat('a', 200) . $i, '');
    }

    $memory = memory_get_usage();
    memory_reset_peak_usage();

    $this->assertSame(Command::SUCCESS, $application->run(new ArrayInput($input), $output));
    // The names alone take more than 1 MB.
    $this->assertLessThan(512 * 1024, memory_get_peak_usage() - $memory);
  }

  /**
   * Create files in the source, each with its path as the content.
   */
  protected function createFiles(array $paths): void {
    foreach ($paths as $path) {
      File::dump(self::$sut . '/files/' . $path, $path);
    }
  }

  /**
   * Write a configuration with 1 profile, from the keys of the profile.
   */
  protected function writeConfig(string $profile): void {
    File::dump(self::$sut . '/sanitizer.yml', sprintf('{sanitizer: {profile: site}, profiles: {site: {%s}}}', $profile));
  }

  protected function createApplication(): Application {
    $application = new Application('1.2.3');
    $application->setAutoExit(FALSE);

    return $application;
  }

  /**
   * Run the command in the process of the test.
   */
  protected function runCommand(string $profile, array $arguments = []): ApplicationTester {
    $this->writeConfig($profile);

    $tester = new ApplicationTester($this->createApplication());
    $tester->run(['command' => 'check files', '--config' => self::$sut . '/sanitizer.yml', 'source' => self::$sut . '/files', ...$arguments], ['capture_stderr_separately' => TRUE]);

    return $tester;
  }

  /**
   * Get the sorted lines of the files, and the lines of the totals.
   */
  protected function parseDisplay(ApplicationTester $tester): array {
    $parts = explode("\n\n", "\n" . $tester->getDisplay(TRUE));
    $this->assertCount(2, $parts);
    $files = array_values(array_filter(explode("\n", $parts[0]), static fn(string $line): bool => $line !== ''));
    sort($files, SORT_STRING);

    return [$files, explode("\n", rtrim($parts[1], "\n"))];
  }

  /**
   * Create the expected lines of the totals.
   */
  protected static function createTotals(int $kept, int $dummies, int $replaced, int $excluded, array $unmatched, int $links = 0, int $specials = 0, int $linked = 0): array {
    return [
      'Files kept: ' . $kept,
      'Files replaced with a dummy: ' . $dummies,
      'Files replaced with a file of the project: ' . $replaced,
      'Files left out: ' . $excluded,
      'Links left out: ' . $links,
      'Sockets, pipes and devices left out: ' . $specials,
      'Kept files with more than 1 name (hard links): ' . $linked,
      'Lines that match no file: ' . count($unmatched),
      ...array_map(static fn(string $name): string => '  ' . $name, $unmatched),
    ];
  }

}
