<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Integration;

use AlexSkrypnyk\File\File;
use DrevOps\Sanitizer\Tests\Benchmark\FileFiller;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Integration test for the files and the files profiles of the benchmark.
 */
#[CoversNothing]
final class BenchmarkFilesTest extends IntegrationTestCase {

  protected function setUp(): void {
    parent::setUp();

    (new FileFiller())->fill(self::$sut . '/source', 40);
  }

  public function testFill(): void {
    $this->assertCount(40, File::scandir(self::$sut . '/source'));

    foreach ([...File::scandir(self::$sut . '/source/images'), ...File::scandir(self::$sut . '/source/styles')] as $image) {
      $this->assertIsArray(getimagesize($image), $image);
    }

    File::dump(self::$sut . '/again/old.txt', 'Old');
    (new FileFiller())->fill(self::$sut . '/again', 40);
    $this->assertSame($this->getHashes(self::$sut . '/source'), $this->getHashes(self::$sut . '/again'));
  }

  #[DataProvider('dataProviderProfiles')]
  public function testProfiles(string $profile, string $expected): void {
    $this->runSanitizer(['export', 'files', '--config=tests/benchmark/files.yml', '--profile=' . $profile, '--cache-dir=' . self::$sut . '/cache', self::$sut . '/source', self::$sut . '/copy']);

    $this->assertProcessSuccessful();
    $this->assertStringContainsString($expected, $this->processGet()->getErrorOutput());
  }

  public static function dataProviderProfiles(): \Iterator {
    yield 'keep' => ['keep-all', "Files kept: 40\nFiles replaced with a dummy: 0\n"];
    yield 'replace' => ['replace-all', "Files kept: 0\nFiles replaced with a dummy: 40\n"];
  }

  /**
   * Get the hash of each file, keyed by its path in the directory.
   */
  protected function getHashes(string $directory): array {
    $hashes = [];

    foreach (File::scandir($directory) as $file) {
      $hashes[substr($file, strlen($directory))] = hash_file('sha256', $file);
    }

    ksort($hashes);

    return $hashes;
  }

}
