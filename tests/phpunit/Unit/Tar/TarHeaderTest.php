<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Unit\Tar;

use AlexSkrypnyk\PhpunitHelpers\UnitTestCase;
use DrevOps\Sanitizer\Tar\TarHeader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Unit test for the headers of a tar archive.
 */
#[CoversClass(TarHeader::class)]
#[Group('files')]
final class TarHeaderTest extends UnitTestCase {

  public function testFields(): void {
    $header = TarHeader::create('a/b.txt', 10, 0640, 1700000000);

    $this->assertSame(512, strlen($header));
    $this->assertSame('a/b.txt', rtrim(substr($header, 0, 100), "\0"));
    $this->assertSame("0000640\0", substr($header, 100, 8));
    $this->assertSame("0000000\0" . "0000000\0", substr($header, 108, 16));
    $this->assertSame("00000000012\0", substr($header, 124, 12));
    $this->assertSame(sprintf("%011o\0", 1700000000), substr($header, 136, 12));
    $this->assertSame('0', $header[156]);
    $this->assertSame("ustar  \0", substr($header, 257, 8));
    $this->assertChecksum($header);
  }

  #[DataProvider('dataProviderSize')]
  public function testSize(int $size, string $expected): void {
    $header = TarHeader::create('a.bin', $size);

    $this->assertSame($expected, substr($header, 124, 12));
    $this->assertChecksum($header);
  }

  public static function dataProviderSize(): \Iterator {
    yield 'empty' => [0, "00000000000\0"];
    yield 'largest octal size' => [8 * 1024 ** 3 - 1, "77777777777\0"];
    yield '8 GB' => [8 * 1024 ** 3, "\x80\0\0\0\0\0\0\x02\0\0\0\0"];
    yield 'largest integer' => [PHP_INT_MAX, "\x80\0\0\0\x7F" . str_repeat("\xFF", 7)];
  }

  #[DataProvider('dataProviderName')]
  public function testName(string $name, bool $is_long): void {
    $header = TarHeader::create($name, 0);
    $this->assertSame($is_long, strlen($header) > 512);
    $this->assertSame(substr($name, 0, 100), rtrim(substr($header, -512, 100), "\0"));
    $this->assertChecksum(substr($header, -512));

    if ($is_long) {
      $this->assertSame(0, strlen($header) % 512);
      $this->assertStringStartsWith('././@LongLink', $header);
      $this->assertSame('L', $header[156]);
      $this->assertSame(sprintf("%011o\0", strlen($name) + 1), substr($header, 124, 12));
      $this->assertSame($name, rtrim(substr($header, 512, -512), "\0"));
      $this->assertChecksum(substr($header, 0, 512));
    }
  }

  public static function dataProviderName(): \Iterator {
    yield '100 bytes' => [str_repeat('a', 100), FALSE];
    yield '101 bytes' => [str_repeat('a', 101), TRUE];
    // With the zero byte at its end, the name fills a block exactly.
    yield '511 bytes' => [str_repeat('a', 511), TRUE];
    yield '512 bytes' => [str_repeat('a', 512), TRUE];
    yield '99 characters of 2 bytes' => [str_repeat('é', 99), TRUE];
  }

  #[DataProvider('dataProviderPadding')]
  public function testPadding(int $size, int $expected): void {
    $this->assertSame(str_repeat("\0", $expected), TarHeader::createPadding($size));
  }

  public static function dataProviderPadding(): \Iterator {
    yield 'empty' => [0, 0];
    yield '1 byte' => [1, 511];
    yield 'almost a block' => [511, 1];
    yield '1 block' => [512, 0];
    yield 'more than a block' => [513, 511];
  }

  /**
   * Assert that the checksum matches the header.
   */
  protected function assertChecksum(string $header): void {
    $bytes = (array) unpack('C*', substr_replace($header, str_repeat(' ', 8), 148, 8));
    $this->assertSame(sprintf("%06o\0 ", array_sum($bytes)), substr($header, 148, 8));
  }

}
