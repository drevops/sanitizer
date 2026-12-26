<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration\Dummy;

use AlexSkrypnyk\File\File;
use AlexSkrypnyk\PhpunitHelpers\Traits\EnvTrait;
use DrevOps\Sanitizer\Config\ConfigException;
use DrevOps\Sanitizer\Dummy\DummyCache;
use DrevOps\Sanitizer\Dummy\DummyGenerator;
use DrevOps\Sanitizer\Dummy\DummyText;
use DrevOps\Sanitizer\Dummy\RasterImage;
use DrevOps\Sanitizer\Dummy\SvgImage;
use DrevOps\Sanitizer\Dummy\TextFile;
use DrevOps\Sanitizer\Files\DirectoryPath;
use DrevOps\Sanitizer\Tests\Integration\IntegrationTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

/**
 * Integration test for the cache of generated dummies.
 */
#[CoversClass(DirectoryPath::class)]
#[CoversClass(DummyCache::class)]
#[CoversClass(DummyGenerator::class)]
#[CoversClass(RasterImage::class)]
#[CoversClass(SvgImage::class)]
#[Group('dummy')]
final class DummyCacheTest extends IntegrationTestCase {

  use EnvTrait;

  /**
   * The directory of the cache.
   */
  protected string $directory;

  protected function setUp(): void {
    parent::setUp();

    $this->directory = self::$sut . '/cache/sanitizer';
  }

  protected function tearDown(): void {
    self::envReset();

    parent::tearDown();
  }

  public function testEntry(): void {
    $cache = $this->openCache();

    $this->assertNull($cache->read('key'));
    $cache->write('key', "content\0");
    $cache->write('empty', '');

    $this->assertSame("content\0", $cache->read('key'));
    $this->assertSame('', $cache->read('empty'));
    $this->assertNull($cache->read('other'));
    $this->assertSame("content\0", $this->openCache()->read('key'));
    $this->assertNull($this->openCache('1.2.4')->read('key'));
    $this->assertNull($cache->getWarning());
    $this->assertCount(2, $this->listEntries());
    $this->assertSame('700', decoct((int) fileperms($this->directory) & 0777));
    $this->assertSame('600', decoct((int) fileperms($this->listEntries()[0]) & 0777));
  }

  #[DataProvider('dataProviderDamagedEntry')]
  public function testDamagedEntry(\Closure $damage): void {
    $cache = $this->openCache();
    $cache->write('key', 'content');
    $file = $this->listEntries()[0];
    $damage($file);

    $this->assertNull($cache->read('key'));

    $cache->write('key', 'content');
    $this->assertSame('content', $cache->read('key'));
    $this->assertNull($cache->getWarning());
  }

  public static function dataProviderDamagedEntry(): \Iterator {
    yield 'empty' => [static fn(string $file): int|false => file_put_contents($file, '')];
    yield 'part of the checksum' => [static fn(string $file): int|false => file_put_contents($file, substr((string) file_get_contents($file), 0, 20))];
    yield 'checksum only' => [static fn(string $file): int|false => file_put_contents($file, substr((string) file_get_contents($file), 0, 64))];
    yield 'part of the content' => [static fn(string $file): int|false => file_put_contents($file, substr((string) file_get_contents($file), 0, -1))];
    yield 'changed content' => [static fn(string $file): int|false => file_put_contents($file, substr((string) file_get_contents($file), 0, -1) . 'x')];
    yield 'more content' => [static fn(string $file): int|false => file_put_contents($file, 'x', FILE_APPEND)];
    // The file takes no space.
    $grow = static function (string $file): void {
      $handle = fopen($file, 'r+b');
      self::assertIsResource($handle);
      ftruncate($handle, 20 * 1024 ** 3);
      fclose($handle);
    };
    yield 'larger than the memory' => [$grow];
    yield 'named pipe' => [static fn(string $file): bool => unlink($file) && posix_mkfifo($file, 0600)];
    yield 'writable by other users' => [static fn(string $file): bool => chmod($file, 0666)];
  }

  public function testLargeContentIsNotSaved(): void {
    $cache = $this->openCache();
    $cache->write('key', str_repeat('x', 16 * 1024 * 1024));

    $this->assertNull($cache->read('key'));
    $this->assertNull($cache->getWarning());
    $this->assertSame([], $this->listEntries());
  }

  public function testSubstituteCharacter(): void {
    $substitute = mb_substitute_character();
    $generator = new DummyGenerator();
    $cache = $this->openCache();

    try {
      foreach ([0x3F, 0x21] as $character) {
        mb_substitute_character($character);
        $this->assertSame($generator->generate('a.pdf', '😀'), $generator->generate('a.pdf', '😀', $cache));
      }
    }
    finally {
      mb_substitute_character($substitute);
    }

    $this->assertCount(2, $this->listEntries());
  }

  public function testEntryUnderAnotherName(): void {
    $cache = $this->openCache();
    $cache->write('a', 'content of a');
    $a = $this->listEntries()[0];
    $cache->write('b', 'content of b');
    $b = array_values(array_diff($this->listEntries(), [$a]))[0];
    copy($a, $b);

    $this->assertNull($cache->read('b'));
  }

  #[DataProvider('dataProviderPermissions')]
  public function testPermissions(int $permissions, bool $is_used): void {
    File::mkdir($this->directory);
    chmod($this->directory, $permissions);

    $cache = $this->openCache();
    $cache->write('key', 'content');

    $this->assertSame($is_used ? 'content' : NULL, $cache->read('key'));
    $this->assertSame($is_used, $cache->getWarning() === NULL);
    $this->assertCount($is_used ? 1 : 0, $this->listEntries());

    if (!$is_used) {
      $this->assertStringContainsString('Other users can write to "' . $this->directory . '"', (string) $cache->getWarning());
    }
  }

  public static function dataProviderPermissions(): \Iterator {
    yield 'owner only' => [0700, TRUE];
    yield 'readable by others' => [0755, TRUE];
    yield 'writable by the group' => [0770, FALSE];
    yield 'writable by everyone' => [0777, FALSE];
    yield 'writable by everyone, sticky' => [01777, FALSE];
  }

  public function testDirectoryOfAnotherUser(): void {
    $cache = new class($this->directory, '1.2.3') extends DummyCache {

      /**
       * {@inheritdoc}
       */
      #[\Override]
      protected function createFile(string $file, string $data): int {
        return parent::createFile($file, $data) + 1;
      }

    };
    $cache->open([]);
    $cache->write('key', 'content');

    $this->assertStringContainsString('or it belongs to one of them.', (string) $cache->getWarning());
    $this->assertSame([], $this->listEntries());
  }

  #[DataProvider('dataProviderUnusable')]
  public function testUnusable(string $path, string $expected_warning): void {
    if ($path === 'locked/cache' && posix_geteuid() === 0) {
      $this->markTestSkipped('The root user can write to every directory.');
    }

    File::dump(self::$sut . '/file', '');
    File::mkdir(self::$sut . '/locked');
    chmod(self::$sut . '/locked', 0555);

    $cache = new DummyCache(self::$sut . '/' . $path, '1.2.3');
    $cache->open([]);
    chmod(self::$sut . '/locked', 0755);
    $cache->write('key', 'content');

    $this->assertNull($cache->read('key'));
    $this->assertSame(sprintf('Dummy files were not saved for later runs. Cannot write to the cache directory "%s/%s": %s.', self::$sut, $path, $expected_warning), $cache->getWarning());
  }

  public static function dataProviderUnusable(): \Iterator {
    yield 'file' => ['file', 'File exists'];
    yield 'no access' => ['locked/cache', 'Permission denied'];
  }

  public function testFailedWrite(): void {
    $cache = $this->openCache();
    $cache->write('a', 'content');
    $entry = $this->listEntries()[0];
    // A directory in place of the entry makes the rename fail.
    unlink($entry);
    File::mkdir($entry . '/directory');

    $cache->write('a', 'content');

    $this->assertStringContainsString('Cannot write to the cache directory', (string) $cache->getWarning());
    $this->assertNull($cache->read('a'));
    $cache->write('b', 'content');
    $this->assertNull($cache->read('b'));
    // No temporary file is left.
    $this->assertSame([basename($entry)], array_values(array_diff(scandir($this->directory) ?: [], ['.', '..'])));
  }

  public function testNoDirectory(): void {
    $cache = new DummyCache(NULL, '1.2.3');
    $cache->open([]);
    $cache->write('key', 'content');

    $this->assertNull($cache->read('key'));
    $this->assertStringContainsString('Set "--cache-dir".', (string) $cache->getWarning());
  }

  #[DataProvider('dataProviderRefused')]
  public function testRefused(string $path, bool $is_refused): void {
    File::mkdir(self::$sut . '/copied/deep');
    symlink(self::$sut . '/copied/deep', self::$sut . '/link');
    $cache = new DummyCache(self::$sut . '/' . $path, '1.2.3');

    if ($is_refused) {
      $this->expectException(ConfigException::class);
      $this->expectExceptionMessage('is inside the source or the target.');
    }

    $cache->open([self::$sut . '/copied']);
    $this->assertNull($cache->getWarning());
  }

  public static function dataProviderRefused(): \Iterator {
    yield 'same directory' => ['copied', TRUE];
    yield 'existing directory below' => ['copied/deep', TRUE];
    yield 'new directory below' => ['copied/new/cache', TRUE];
    yield 'link' => ['link', TRUE];
    yield 'below a link' => ['link/new/cache', TRUE];
    yield 'missing directory and back' => ['missing/../copied/./new', TRUE];
    yield 'link and back' => ['link/../new', TRUE];
    yield 'beside' => ['copied-cache', FALSE];
    yield 'out and back' => ['copied/../cache', FALSE];
  }

  public function testRelativePath(): void {
    $directory = (string) getcwd();
    chdir(self::$sut);

    try {
      $cache = new DummyCache('cache/sanitizer', '1.2.3');
      $cache->open([]);
      $cache->write('key', 'content');
    }
    finally {
      chdir($directory);
    }

    $this->assertSame('content', $cache->read('key'));
    $this->assertCount(1, $this->listEntries());
  }

  #[DataProvider('dataProviderDefaultPath')]
  public function testDefaultPath(?string $cache_home, ?string $home, ?string $expected): void {
    foreach (['XDG_CACHE_HOME' => $cache_home, 'HOME' => $home] as $name => $value) {
      if ($value === NULL) {
        self::envUnset($name);
      }
      else {
        self::envSet($name, $value);
      }
    }

    $this->assertSame($expected, DummyCache::getDefaultPath());
  }

  public static function dataProviderDefaultPath(): \Iterator {
    yield 'home' => [NULL, '/home/site', '/home/site/.cache/sanitizer'];
    yield 'cache home' => ['/var/cache/site', '/home/site', '/var/cache/site/sanitizer'];
    yield 'slash at the end' => [NULL, '/home/site/', '/home/site/.cache/sanitizer'];
    yield 'relative cache home' => ['cache', '/home/site', '/home/site/.cache/sanitizer'];
    yield 'empty cache home' => ['', '/home/site', '/home/site/.cache/sanitizer'];
    yield 'relative home' => [NULL, 'site', NULL];
    yield 'nothing' => [NULL, NULL, NULL];
  }

  #[DataProvider('dataProviderGenerated')]
  public function testGenerated(string $name, string $content, int $expected_entries): void {
    $original = self::$sut . '/original/John Smith/' . $name;
    File::dump($original, $content);
    $cache = $this->openCache();
    $generator = new DummyGenerator();
    $expected = $generator->generate($original, 'A dummy page.');

    $this->assertSame($expected, $generator->generate($original, 'A dummy page.', $cache));
    $this->assertSame($expected, (new DummyGenerator())->generate($original, 'A dummy page.', $cache));
    $this->assertCount($expected_entries, $this->listEntries());

    foreach ($this->listEntries() as $file) {
      $this->assertMatchesRegularExpression('/^dummy-[0-9a-f]{64}$/', basename($file));
      $this->assertStringNotContainsString('Smith', File::read($file));
    }
  }

  public static function dataProviderGenerated(): \Iterator {
    foreach (['txt', 'pdf', 'docx', 'zip', 'gz', 'tar', 'tar.gz', 'svgz'] as $extension) {
      yield $extension => ['Smith.' . $extension, '', 1];
    }

    yield 'svg' => ['Smith.svg', '<svg width="3" height="4"/>', 1];
    yield 'template' => ['Smith.mp3', '', 0];
    yield 'image without a size' => ['Smith.png', '', 0];
    yield 'unknown type' => ['a.Smith', '', 0];
  }

  public function testNewEntries(): void {
    $small = self::$sut . '/small.svg';
    $large = self::$sut . '/large.svg';
    File::dump($small, '<svg width="3" height="4"/>');
    File::dump($large, '<svg width="30" height="40"/>');
    $generator = new DummyGenerator();
    $cache = $this->openCache();

    $contents = [
      $generator->generate($small, 'a', $cache),
      $generator->generate($small, 'b', $cache),
      $generator->generate($large, 'a', $cache),
      $generator->generate($small . 'z', 'a', $cache),
    ];
    $this->assertCount(4, array_unique($contents));
    $this->assertCount(4, $this->listEntries());

    $generator->generate($small, 'a', $this->openCache('1.2.4'));
    $this->assertCount(5, $this->listEntries());
  }

  #[Group('gd')]
  #[RequiresPhpExtension('gd')]
  public function testImage(): void {
    $counter = new class() extends RasterImage {

      /**
       * The number of images that were drawn.
       */
      public int $count = 0;

      /**
       * {@inheritdoc}
       */
      #[\Override]
      public function create(string $format, array $size, DummyText $text): ?string {
        $this->count++;

        return parent::create($format, $size, $text);
      }

    };
    $generator = new DummyGenerator($counter);
    $cache = $this->openCache();

    foreach (['a' => [30, 20], 'b' => [30, 20], 'c' => [20, 30]] as $name => [$width, $height]) {
      imagepng(imagecreatetruecolor($width, $height), self::$sut . '/' . $name . '.png');
      $size = getimagesizefromstring($generator->generate(self::$sut . '/' . $name . '.png', 'a', $cache));
      $this->assertIsArray($size);
      $this->assertSame([$width, $height], [$size[0], $size[1]]);
    }

    $this->assertSame(2, $counter->count);
    $this->assertCount(2, $this->listEntries());
  }

  public function testImageThatCannotBeDrawn(): void {
    $image = new class() extends RasterImage {

      /**
       * {@inheritdoc}
       */
      #[\Override]
      public function measure(string $path, string $format): array {
        return [30, 20];
      }

      /**
       * {@inheritdoc}
       */
      #[\Override]
      public function create(string $format, array $size, DummyText $text): ?string {
        return NULL;
      }

    };
    $generator = new DummyGenerator($image);
    $expected = File::read(self::$root . '/resources/dummies/dummy.png');

    $this->assertSame($expected, $generator->generate('a.png'));
    $this->assertSame($expected, $generator->generate('a.png', 'a', $this->openCache()));
    $this->assertSame([], $this->listEntries());
  }

  public function testDamagedDummyIsGeneratedAgain(): void {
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
    $generator = new DummyGenerator(textFile: $counter);
    $cache = $this->openCache();
    $expected = $generator->generate('a.txt', 'a', $cache);
    file_put_contents($this->listEntries()[0], 'damaged');

    $this->assertSame($expected, $generator->generate('b.txt', 'a', $cache));
    $this->assertSame($expected, $generator->generate('c.txt', 'a', $cache));
    $this->assertSame(2, $counter->count);
  }

  /**
   * Open the cache.
   */
  protected function openCache(string $version = '1.2.3'): DummyCache {
    $cache = new DummyCache($this->directory, $version);
    $cache->open([]);

    return $cache;
  }

  /**
   * List the entries of the cache.
   *
   * @return list<string>
   *   The paths.
   */
  protected function listEntries(): array {
    return glob($this->directory . '/dummy-*') ?: [];
  }

}
