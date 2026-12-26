<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Unit\Dummy;

use AlexSkrypnyk\PhpunitHelpers\UnitTestCase;
use DrevOps\Sanitizer\Dummy\FileType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Unit test for the types of files.
 */
#[CoversClass(FileType::class)]
#[Group('dummy')]
final class FileTypeTest extends UnitTestCase {

  #[DataProvider('dataProviderFromPath')]
  public function testFromPath(string $path, string $expected): void {
    $this->assertSame($expected, FileType::fromPath($path));
  }

  public static function dataProviderFromPath(): \Iterator {
    yield 'extension' => ['a/b.pdf', 'pdf'];
    yield 'uppercase' => ['A.PDF', 'pdf'];
    yield 'alias' => ['a.jpeg', 'jpg'];
    yield 'double extension' => ['a.tar.gz', 'tar.gz'];
    yield 'alias of a double extension' => ['a.tgz', 'tar.gz'];
    yield 'last extension' => ['a.docx.pdf', 'pdf'];
    yield 'no extension' => ['a', ''];
    yield 'dot in a directory' => ['a.pdf/b', ''];
    yield 'dot at the end' => ['a.', ''];
    yield 'unknown extension' => ['a.xyz', 'xyz'];
  }

  #[DataProvider('dataProviderGetExtensions')]
  public function testGetExtensions(string $type, array $expected): void {
    $this->assertSame($expected, FileType::getExtensions($type));
  }

  public static function dataProviderGetExtensions(): \Iterator {
    yield 'with aliases' => ['jpg', ['jpg', 'jfif', 'jpe', 'jpeg']];
    yield 'without aliases' => ['pdf', ['pdf']];
    yield 'no extension' => ['', []];
  }

}
