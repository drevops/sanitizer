<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Unit\Files;

use AlexSkrypnyk\PhpunitHelpers\UnitTestCase;
use DrevOps\Sanitizer\Config\ConfigException;
use DrevOps\Sanitizer\Files\Pattern;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Unit test for the patterns of the files map.
 */
#[CoversClass(Pattern::class)]
#[Group('files')]
final class PatternTest extends UnitTestCase {

  /**
   * Test which paths a pattern matches.
   *
   * @param string $pattern
   *   The pattern.
   * @param list<string> $matching
   *   Paths that match.
   * @param list<string> $other
   *   Paths that don't match.
   */
  #[DataProvider('dataProviderMatches')]
  public function testMatches(string $pattern, array $matching, array $other): void {
    $pattern = Pattern::fromMap($pattern);

    foreach ($matching as $path) {
      $this->assertTrue($pattern->matches($path), sprintf('"%s" matches.', $path));
    }

    foreach ($other as $path) {
      $this->assertFalse($pattern->matches($path), sprintf('"%s" does not match.', $path));
    }
  }

  public static function dataProviderMatches(): \Iterator {
    // The table in section 5 of the specification.
    yield 'spec: name' => ['logo.svg', ['logo.svg'], ['uploads/logo.svg']];
    yield 'spec: files of a directory' => ['icons/*', ['icons/home.svg'], ['icons/social/x.svg']];
    yield 'spec: files below a directory' => ['icons/**', ['icons/home.svg', 'icons/social/x.svg'], ['old/icons/home.svg']];
    yield 'spec: extension at the top' => ['*.pdf', ['report.pdf'], ['2024/report.pdf']];
    yield 'spec: extension anywhere' => ['**/*.pdf', ['report.pdf', '2024/report.pdf', '2024/SCAN.PDF'], ['2024/report.pdf.txt']];
    yield 'spec: directory anywhere' => ['**/private/**', ['private/a.txt', '2024/private/b/a.txt'], ['private.txt']];
    yield 'spec: every file' => ['**', ['a', 'a.txt', 'a/b/c.txt', '.htaccess'], []];
    yield 'spec: brackets are ordinary' => ['photo[1].jpg', ['photo[1].jpg'], ['photo1.jpg']];
    yield 'spec: question mark is ordinary' => ['why?.txt', ['why?.txt'], ['whys.txt', 'why.txt']];
    yield 'spec: name, not a directory' => ['tmp', ['tmp'], ['tmp/a.txt']];
    yield 'spec: directory' => ['tmp/**', ['tmp/a.txt', 'tmp/a/b.txt'], ['tmp', 'tmp2/a.txt']];
    yield 'spec: expression without case' => ['/invoice-\d+/i', ['2024/Invoice-7.pdf'], ['2024/invoice.pdf']];
    yield 'spec: expression at the start' => ['/^forms\//', ['forms/a.pdf'], ['old/forms/a.pdf']];

    yield 'dot at the start' => ['*', ['.env', 'a'], ['a/.env']];
    yield 'wildcard for no characters' => ['a*.txt', ['a.txt', 'ab.txt'], ['b.txt', 'a/b.txt']];
    yield 'several wildcards' => ['css/css_*.*', ['css/css_1.css', 'css/css_1.css.gz'], ['css/main.css']];
    yield 'directories in the middle' => ['a/**/b.txt', ['a/b.txt', 'a/x/b.txt', 'a/x/y/b.txt'], ['a/xb.txt', 'b.txt']];
    yield 'repeated directories' => ['**/**/**', ['a', 'a/b/c'], []];
    yield 'repeated directories in the middle' => ['a/**/**/b.txt', ['a/b.txt', 'a/x/y/b.txt'], ['a/xb.txt']];
    yield 'case of the pattern' => ['Docs/*.PDF', ['docs/a.pdf', 'DOCS/A.PDF'], []];
    yield 'case of a letter with an accent' => ['É.txt', ['É.txt', 'É.TXT', 'é.txt'], ['e.txt']];
    yield 'case of other alphabets' => ['документы/**/σ*.PDF', ['ДОКУМЕНТЫ/Σ1.pdf', 'Документы/a/σ.pdf'], ['документ/σ.pdf']];
    yield 'case of a directory above' => ['**/ŻÓŁĆ/**', ['a/żółć/b/c.txt'], ['a/żółc/b.txt']];
    yield 'special characters' => ['a+(b)|^$.{1}\\#~.txt', ['a+(b)|^$.{1}\\#~.txt'], ['aa(b)|^$.{1}\\#~.txt']];
    yield 'backslash before a wildcard' => ['a\\*', ['a\\', 'a\\b'], ['a*', 'ab']];
    yield 'line break in a name' => ['*.txt', ["a\nb.txt"], ["a.txt\n"]];
    yield 'invalid UTF-8' => ['*.txt', ["\xFF.txt", "\x80\xFE\xFF\xC3.TXT"], ["\xFF/a.txt", "\xFF.txt\n"]];
    yield 'case of a letter beside invalid UTF-8' => ['é/**', ["É/\xFF.txt", "é/\xE9/a.txt"], ["e/\xFF.txt", "\xC9/a.txt"]];
    yield 'invalid UTF-8 in the pattern' => ["\xFFé*", ["\xFFÉ", "\xFFéa\xFE"], ["\xFEé", 'é', "\xFF\xE9"]];
    yield 'surrogate, long form and character after the last one' => ['a*b', ["a\xED\xA0\x80b", "a\xC0\xAFb", "a\xF4\x90\x80\x80b"], ["a\xC0/b"]];
    yield 'expression with case' => ['/invoice-\d/', ['invoice-1'], ['Invoice-1']];
    yield 'expression with UTF-8' => ['/^.\.txt$/u', ['é.txt'], ['ab.txt']];
    yield 'expression without UTF-8' => ['/^.\.txt$/', ['e.txt'], ['é.txt']];
    yield 'expression with both flags' => ['/^é$/iu', ['É'], []];
    yield 'expression without case and without UTF-8' => ['/^é$/i', ['é'], ['É']];
  }

  public function testMatchesFailure(): void {
    $this->assertNull(Pattern::fromMap('/a$/u')->matches("\xFF/a"));
  }

  public function testMatchesEveryInvalidByte(): void {
    for ($code = 0x80; $code <= 0xFF; $code++) {
      $byte = chr($code);
      $pattern = Pattern::fromPath($byte . '.txt');

      $this->assertTrue($pattern->matches($byte . '.TXT'), bin2hex($byte));
      $this->assertFalse($pattern->matches(chr($code === 0xFF ? 0x80 : $code + 1) . '.txt'), bin2hex($byte));
    }
  }

  #[DataProvider('dataProviderError')]
  public function testError(string $pattern, string $expected_message): void {
    $this->expectException(ConfigException::class);
    $this->expectExceptionMessage($expected_message);

    Pattern::fromMap($pattern);
  }

  public static function dataProviderError(): \Iterator {
    yield 'spec: part of a name' => ['icons/**.svg', 'The path pattern "icons/**.svg" is wrong: "**" has to be a whole part of the path.'];
    yield 'spec: directory' => ['tmp/', 'The path pattern "tmp/" is wrong: it ends with "/". For every file in a directory, use "tmp/**".'];
    yield 'spec: expression like a directory' => ['/icons/', 'The path pattern "/icons/" is wrong: it is a regular expression that looks like a directory.'];
    yield 'empty' => ['', 'A path pattern is empty.'];
    yield '3 asterisks' => ['a/***', '"**" has to be a whole part of the path'];
    yield 'name after the directories' => ['**a/b', '"**" has to be a whole part of the path'];
    yield 'empty part' => ['a//b', 'an empty part, "." or ".." is never in the path of a file'];
    yield 'current directory' => ['./a', 'an empty part, "." or ".." is never in the path of a file'];
    yield 'parent directory' => ['a/../b', 'an empty part, "." or ".." is never in the path of a file'];
    yield 'expression without an end' => ['/^icons', 'a regular expression has to end with "/"'];
    yield 'only a slash' => ['/', 'a regular expression has to end with "/"'];
    yield 'expression with a slash inside' => ['/^forms/a$/', 'a regular expression has to end with "/"'];
    yield 'expression with an escaped end' => ['/a\/', 'a regular expression has to end with "/"'];
    yield 'expression with another flag' => ['/^a/x', 'a regular expression has to end with "/"'];
    yield 'expression with a line break after it' => ["/^a/\n", 'a regular expression has to end with "/"'];
    yield 'empty expression' => ['//', 'looks like a directory'];
    yield 'expression with only a dot' => ['/a.b/', 'looks like a directory'];
    yield 'invalid expression' => ['/(a/', 'The path pattern "/(a/" is wrong: it is not a valid regular expression.'];
  }

  #[DataProvider('dataProviderFromPathError')]
  public function testFromPathError(string $pattern, string $expected_message): void {
    $this->expectException(ConfigException::class);
    $this->expectExceptionMessage($expected_message);

    Pattern::fromPath($pattern);
  }

  public static function dataProviderFromPathError(): \Iterator {
    yield 'expression' => ['/invoice-\d+/i', 'a path cannot start with "/"'];
    yield 'absolute path' => ['/tmp', 'a path cannot start with "/"'];
    yield 'directory' => ['tmp/', 'it ends with "/"'];
  }

  #[DataProvider('dataProviderCanMatchType')]
  public function testCanMatchType(string $pattern, string $type, bool $expected): void {
    $this->assertSame($expected, Pattern::fromMap($pattern)->canMatchType($type));
  }

  public static function dataProviderCanMatchType(): \Iterator {
    yield 'spec: other extension' => ['forms/*.docx', 'pdf', FALSE];
    yield 'spec: every file of a directory' => ['forms/**', 'pdf', TRUE];
    yield 'same extension' => ['forms/*.PDF', 'pdf', TRUE];
    yield 'other name of the extension' => ['*.jpeg', 'jpg', TRUE];
    yield 'name' => ['forms/a.pdf', 'pdf', TRUE];
    yield 'name with another extension' => ['forms/a.docx', 'pdf', FALSE];
    yield 'name without an extension' => ['LICENSE', '', TRUE];
    yield 'wildcard at the end' => ['a.docx*', 'pdf', TRUE];
    yield 'end of the extension' => ['*f', 'pdf', TRUE];
    yield 'other end of the extension' => ['*x', 'pdf', FALSE];
    yield 'extension without its dot' => ['*pdf', 'pdf', TRUE];
    yield 'end of another name of the extension' => ['*eg', 'jpg', TRUE];
    yield 'no extension' => ['*pdf', '', TRUE];
    yield 'extension for a file without one' => ['*.pdf', '', FALSE];
    yield 'wildcard inside the extension' => ['*.p*df', 'pdf', TRUE];
    yield 'wildcard inside the extension, for a file without one' => ['*.p*df', '', FALSE];
    yield 'any extension' => ['a.*', 'pdf', TRUE];
    yield 'any extension, for a name that ends with a dot' => ['a.*', '', TRUE];
    yield 'last part of a double extension' => ['*.gz', 'tar.gz', TRUE];
    yield 'single extension' => ['*.gz', 'gz', TRUE];
    yield 'double extension for a single one' => ['*.tar.gz', 'gz', FALSE];
    yield 'expression' => ['/\.docx$/', 'pdf', TRUE];
  }

}
