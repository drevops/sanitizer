<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration;

use AlexSkrypnyk\File\File;
use DrevOps\Sanitizer\Dummy\DummyGenerator;
use DrevOps\Sanitizer\Dummy\FileType;
use DrevOps\Sanitizer\Dummy\TarFile;
use DrevOps\Sanitizer\Dummy\ZipFile;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Finder\Finder;

/**
 * Tests that "export files" leaks nothing from any kind of file.
 *
 * Every original has a mark in its name, its content and its metadata, and the
 * tests search for the marks. Every kind of file is there with a "keep" rule
 * too, which shows that the search finds its marks.
 */
#[CoversNothing]
#[Group('files')]
final class FilesLeakTest extends IntegrationTestCase {

  /**
   * The directories of the source, which have the same files.
   */
  protected const array SECTIONS = ['one', 'two'];

  /**
   * The directories in each section. Only the last 3 have a rule.
   */
  protected const array ACTIONS = ['dummy', 'keep', 'exclude', 'file'];

  protected const string MAP = "{'*/keep/**': keep, '*/exclude/**': exclude, '*/file/**': {file: replacement.txt}}";

  /**
   * The directory that a test made unreadable.
   */
  protected string $locked = '';

  /**
   * The places of the marks, keyed by mark.
   *
   * @var array<string, string>
   */
  protected array $places = [];

  protected function setUp(): void {
    parent::setUp();

    File::dump(self::$sut . '/replacement.txt', 'The file of the project');
    File::dump(self::$sut . '/sanitizer.yml', sprintf('{sanitizer: {profile: site}, profiles: {site: {files: {map: %s}}}}', self::MAP));
    File::mkdir(self::$sut . '/system');
  }

  protected function tearDown(): void {
    if ($this->locked !== '') {
      chmod($this->locked, 0755);
    }

    parent::tearDown();
  }

  public function testNothingLeaksToDirectory(): void {
    $source = $this->createSource('source');

    $this->exportFiles([$source, self::$sut . '/copy']);

    $this->assertProcessSuccessful();
    $this->assertSanitized(self::$sut . '/copy', self::SECTIONS);
    $this->assertSame([], $this->findLeaks($this->processGet()->getOutput()));
    $this->assertNoOtherLeaks(['source', 'copy']);
  }

  public function testNothingLeaksToArchive(): void {
    $source = $this->createSource('source');

    $this->exportFiles([$source]);

    $this->assertProcessSuccessful();
    $this->assertArchiveSanitized(self::SECTIONS);
    $this->assertNoOtherLeaks(['source']);
  }

  public function testNothingLeaksInPlace(): void {
    $source = $this->createSource('source');

    $this->exportFiles(['--in-place', $source]);

    $this->assertProcessSuccessful();
    $this->assertSanitized($source, self::SECTIONS);
    $this->assertSame([], $this->findLeaks($this->processGet()->getOutput()));
    $this->assertNoOtherLeaks(['source']);
  }

  #[DataProvider('dataProviderNothingLeaksFromFailedRun')]
  public function testNothingLeaksFromFailedRun(string $target): void {
    if (posix_geteuid() === 0) {
      $this->markTestSkipped('The root user can read every directory.');
    }

    $source = $this->createSource('source');
    // The app reads a directory in this order too, so it fails after all files
    // of the other section are done.
    $sections = array_values(array_intersect(scandir($source, SCANDIR_SORT_NONE) ?: [], self::SECTIONS));
    $this->assertCount(2, $sections);
    [$done, $locked] = $sections;
    $this->locked = $source . '/' . $locked;
    chmod($this->locked, 0000);

    $arguments = match ($target) {
      'directory' => [$source, self::$sut . '/copy'],
      'archive' => [$source],
      default => ['--in-place', $source],
    };
    $this->exportFiles($arguments);

    $this->assertSame(Command::FAILURE, $this->processGet()->getExitCode());
    $this->assertProcessErrorOutputContains(sprintf('/source/%s" cannot be read.', $locked));
    // The cache shows that the run got to the dummies.
    $this->assertNotSame([], $this->readFiles(self::$sut . '/cache'));
    chmod($this->locked, 0755);
    $this->assertNoOtherLeaks(['source']);

    if ($target === 'archive') {
      $this->assertArchiveSanitized([$done]);

      return;
    }

    $this->assertSame([], $this->findLeaks($this->processGet()->getOutput()));

    if ($target === 'directory') {
      $this->assertDirectoryDoesNotExist(self::$sut . '/copy');

      return;
    }

    $this->assertSanitized($source . '/' . $done, [$done], $done . '/');

    $this->exportFiles($arguments);

    $this->assertProcessSuccessful();
    $this->assertSanitized($source, self::SECTIONS);
    $this->assertNoOtherLeaks(['source']);
  }

  public static function dataProviderNothingLeaksFromFailedRun(): \Iterator {
    yield 'directory' => ['directory'];
    yield 'archive' => ['archive'];
    yield 'in place' => ['in place'];
  }

  /**
   * Test that a copy and the cache don't depend on names or content.
   *
   * This finds a leak that a search can't, such as a hash of a name, a
   * compressed text or a pixel.
   */
  public function testOriginalsDoNotChangeResult(): void {
    $copies = ['first' => [], 'second' => []];
    $caches = [];

    foreach (['first', 'second'] as $seed) {
      $this->exportFiles([$this->createSource($seed), self::$sut . '/copy-' . $seed], 'cache-' . $seed);
      $this->assertProcessSuccessful();
      $caches[$seed] = $this->readFiles(self::$sut . '/cache-' . $seed);

      foreach ($this->readFiles(self::$sut . '/copy-' . $seed) as $path => $content) {
        if (!str_contains($path, '/keep/')) {
          $copies[$seed][str_replace(self::getMark($seed, 'name'), 'name', $path)] = $content;
        }
      }
    }

    $this->assertNotSame([], $caches['first']);
    // Comparing the lists first keeps binary content out of a failure message.
    $this->assertSame(array_keys($caches['first']), array_keys($caches['second']));
    $this->assertSame([], array_keys(array_diff_assoc($caches['first'], $caches['second'])));
    $this->assertCount(2 * 2 * count(self::getExtensions()), $copies['first']);
    $this->assertSame(array_keys($copies['first']), array_keys($copies['second']));
    $this->assertSame([], array_keys(array_diff_assoc($copies['first'], $copies['second'])));
  }

  /**
   * Run the export as a separate process, with every message.
   *
   * @param list<string> $arguments
   *   The source, the target and the options.
   * @param string $cache
   *   The name of the cache directory.
   */
  protected function exportFiles(array $arguments, string $cache = 'cache'): void {
    // Files that the run leaves in these directories are searched too.
    $variables = ['HOME' => self::$sut . '/system', 'TMPDIR' => self::$sut . '/system'];
    $this->processRun('./bin/sanitizer', ['--no-interaction', '-vvv', 'export', 'files', '--config=' . self::$sut . '/sanitizer.yml', '--cache-dir=' . self::$sut . '/' . $cache, ...$arguments], [], $variables);
  }

  /**
   * Assert that only the kept files of a directory have marks: their own.
   *
   * @param string $directory
   *   The directory to search.
   * @param list<string> $sections
   *   The sections that it has.
   * @param string $prefix
   *   The path from the source to the directory, with "/" at the end.
   */
  protected function assertSanitized(string $directory, array $sections, string $prefix = ''): void {
    $files = $this->readFiles($directory);
    $actual = array_filter(array_map($this->findLeaks(...), $files));
    $expected = [];

    foreach ($sections as $section) {
      foreach (self::getExtensions() as $extension) {
        $path = $section . '/keep/' . self::getFileName('source', $extension);
        $expected[substr($path, strlen($prefix))] = self::getPlaces($section, 'keep', $extension);
      }
    }

    ksort($expected, SORT_STRING);
    $this->assertSame($expected, $actual);
    // Every file is there, except the ones that a rule leaves out.
    $this->assertCount(count($sections) * 3 * count(self::getExtensions()), $files);
  }

  /**
   * Assert that an archive on standard output has only names and kept files.
   *
   * @param list<string> $sections
   *   The sections that it has.
   */
  protected function assertArchiveSanitized(array $sections): void {
    $expected = ['name'];

    foreach ($sections as $section) {
      foreach (self::getExtensions() as $extension) {
        $expected = [...$expected, ...self::getPlaces($section, 'keep', $extension)];
      }
    }

    sort($expected, SORT_STRING);
    $this->assertSame($expected, $this->findLeaks($this->processGet()->getOutput()));
  }

  /**
   * Assert that the messages and every other file of the run have no marks.
   *
   * @param list<string> $directories
   *   The names of the directories that were searched already.
   */
  protected function assertNoOtherLeaks(array $directories): void {
    $this->assertSame([], $this->findLeaks($this->processGet()->getErrorOutput()));

    $files = $this->readFiles(self::$sut, $directories);
    $this->assertNotSame([], preg_grep('#^cache/dummy-#', array_keys($files)));

    foreach ($files as $path => $content) {
      $this->assertSame([], $this->findLeaks($path . "\n" . $content), $path);
    }
  }

  /**
   * Find the places whose marks are in a text, as they are or in hexadecimal.
   *
   * @return list<string>
   *   The places, sorted.
   */
  protected function findLeaks(string $text): array {
    preg_match_all('/mark[a-p]{12}/i', $text, $marks);
    preg_match_all('/' . bin2hex('mark') . '(?:[0-9a-f]{2}){12}/i', $text, $encoded_marks);
    $leaks = [];

    foreach ([...$marks[0], ...array_map(static fn(string $mark): string => (string) hex2bin($mark), $encoded_marks[0])] as $mark) {
      $leaks[] = $this->places[strtolower($mark)] ?? 'unknown mark ' . $mark;
    }

    $leaks = array_values(array_unique($leaks));
    sort($leaks, SORT_STRING);

    return $leaks;
  }

  /**
   * Read every file in a directory, keyed by its path.
   *
   * @param string $directory
   *   The directory.
   * @param list<string> $excluded
   *   The names of directories to leave out.
   *
   * @return array<string, string>
   *   The content of the files, sorted by path.
   */
  protected function readFiles(string $directory, array $excluded = []): array {
    $contents = [];

    foreach ((new Finder())->files()->ignoreDotFiles(FALSE)->ignoreVCS(FALSE)->in($directory)->exclude($excluded) as $file) {
      $contents[$file->getRelativePathname()] = $file->getContents();
    }

    ksort($contents, SORT_STRING);

    return $contents;
  }

  /**
   * Create a source with every kind of file in every directory.
   *
   * @param string $seed
   *   The name of the source. Another name gives other marks.
   *
   * @return string
   *   The path to the source.
   */
  protected function createSource(string $seed): string {
    $source = self::$sut . '/' . $seed;
    $this->places[self::getMark($seed, 'name')] = 'name';

    foreach (self::SECTIONS as $section) {
      foreach (self::ACTIONS as $action) {
        foreach (self::getExtensions() as $extension) {
          $marks = [];

          foreach (self::getPlaces($section, $action, $extension) as $place) {
            $marks[] = $mark = self::getMark($seed, $place);
            $this->places[$mark] = $place;
          }

          File::dump($source . '/' . $section . '/' . $action . '/' . self::getFileName($seed, $extension), self::createOriginal($extension, ...$marks));
        }
      }
    }

    return $source;
  }

  /**
   * Get the extensions of every kind of file.
   *
   * They come from the app, so a new type can't be left out of the tests.
   *
   * @return list<string>
   *   The extensions. An empty one is for a file without an extension.
   */
  protected static function getExtensions(): array {
    /** @var list<string> $types */
    $types = (new \ReflectionClassConstant(DummyGenerator::class, 'GENERATED_TYPES'))->getValue();

    foreach (glob(self::$root . '/resources/dummies/dummy.*') ?: [] as $template) {
      $types[] = substr($template, (int) strrpos($template, '/dummy.') + 7);
    }

    return array_values(array_unique(['', 'unknown', ...array_merge(...array_map(FileType::getExtensions(...), $types))]));
  }

  /**
   * Get the name of a file, which has a mark in it.
   */
  protected static function getFileName(string $seed, string $extension): string {
    return self::getMark($seed, 'name') . ($extension === '' ? '' : '.' . $extension);
  }

  /**
   * Get the places of the marks inside a file.
   *
   * @return array{string, string}
   *   The content and the metadata.
   */
  protected static function getPlaces(string $section, string $action, string $extension): array {
    $path = $section . '/' . $action . '/' . $extension;

    return [$path . ' content', $path . ' metadata'];
  }

  /**
   * Get the mark of a place. It has only letters, so no format escapes it.
   */
  protected static function getMark(string $seed, string $place): string {
    return 'mark' . strtr(substr(hash('sha256', $seed . ' ' . $place), 0, 12), '0123456789', 'ghijklmnop');
  }

  /**
   * Create a file with both marks as plain text in it.
   *
   * Nothing is compressed, so the search finds the marks of a kept file.
   */
  protected static function createOriginal(string $extension, string $content, string $metadata): string {
    $type = FileType::fromPath('a.' . $extension);
    $template = self::$root . '/resources/dummies/dummy.' . $type;
    $data = is_file($template) ? File::read($template) : '';
    $svg = sprintf('<svg xmlns="http://www.w3.org/2000/svg" width="30" height="20"><metadata>%s</metadata><text>%s</text></svg>', $metadata, $content);

    return match ($type) {
      // The pixels of a row are the letters of the mark.
      'png' => "\x89PNG\r\n\x1A\n" . self::createPngChunk('IHDR', pack('NNCCCCC', strlen($content), 10, 8, 0, 0, 0, 0)) . self::createPngChunk('tEXt', "Author\0" . $metadata) . self::createPngChunk('IDAT', (string) gzcompress(str_repeat("\0" . $content, 10), 0)) . self::createPngChunk('IEND', ''),
      // These formats always compress pixels, so the content is after the end.
      'gif' => substr($data, 0, 19) . "\x21\xFE" . chr(strlen($metadata)) . $metadata . "\0" . substr($data, 19) . $content,
      'jpg' => substr($data, 0, 2) . "\xFF\xFE" . pack('n', strlen($metadata) + 2) . $metadata . substr($data, 2) . $content,
      'webp' => 'RIFF' . pack('V', strlen($data) + strlen($metadata)) . substr($data, 8) . 'XMP ' . pack('V', strlen($metadata)) . $metadata . $content,
      'avif' => $data . pack('N', strlen($metadata) + 8) . 'free' . $metadata . $content,
      'svg' => $svg,
      'svgz' => (string) gzencode($svg, 0),
      'pdf' => sprintf("%%PDF-1.4\n1 0 obj << /Author (%s) >> endobj\nBT (%s) Tj ET\n%%%%EOF\n", $metadata, $content),
      'rtf' => sprintf('{\rtf1{\info{\author %s}}%s}', $metadata, $content),
      'html' => sprintf('<html><head><meta name="author" content="%s"></head><body>%s</body></html>', $metadata, $content),
      'zip' => (new ZipFile())->create([$metadata => $content]),
      'docm', 'docx', 'dotx', 'potx', 'ppsx', 'pptm', 'pptx', 'xlsm', 'xlsx', 'xltx' => (new ZipFile())->create(['docProps/core.xml' => $metadata, 'document.xml' => $content]),
      'odg', 'odp', 'ods', 'odt' => (new ZipFile())->create(['mimetype' => 'application/vnd.oasis.opendocument', 'meta.xml' => $metadata, 'content.xml' => $content]),
      'tar' => (new TarFile())->create($metadata, $content),
      'tar.gz' => (string) gzencode((new TarFile())->create($metadata, $content), 0),
      // The header has the name of the file that was compressed.
      'gz' => "\x1F\x8B\x08\x08\0\0\0\0\0\xFF" . $metadata . "\0" . gzdeflate($content, 0) . pack('VV', crc32($content), strlen($content)),
      // The app never opens these files.
      default => $data . $metadata . "\n" . $content,
    };
  }

  /**
   * Create a chunk of a PNG image.
   */
  protected static function createPngChunk(string $type, string $data): string {
    return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
  }

}
