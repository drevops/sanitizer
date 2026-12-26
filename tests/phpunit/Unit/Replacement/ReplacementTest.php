<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Unit\Replacement;

use AlexSkrypnyk\PhpunitHelpers\UnitTestCase;
use DrevOps\Sanitizer\Database\Replacement\FakerValue;
use DrevOps\Sanitizer\Database\Replacement\Keep;
use DrevOps\Sanitizer\Database\Replacement\RandomizeEmail;
use DrevOps\Sanitizer\Database\Replacement\RandomizeNumber;
use DrevOps\Sanitizer\Database\Replacement\RandomizeText;
use DrevOps\Sanitizer\Database\Replacement\ReplacementInterface;
use DrevOps\Sanitizer\Database\Replacement\SetNull;
use DrevOps\Sanitizer\Database\Replacement\SetValue;
use DrevOps\Sanitizer\Database\Replacement\Template;
use Faker\Factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/**
 * Unit test for the replacements of a whole value.
 */
#[CoversClass(FakerValue::class)]
#[CoversClass(Keep::class)]
#[CoversClass(RandomizeEmail::class)]
#[CoversClass(RandomizeNumber::class)]
#[CoversClass(RandomizeText::class)]
#[CoversClass(SetNull::class)]
#[CoversClass(SetValue::class)]
#[CoversClass(Template::class)]
final class ReplacementTest extends UnitTestCase {

  #[DataProvider('dataProviderFixed')]
  public function testFixed(ReplacementInterface $replacement, string|int|float|bool $value, string|int|float|bool|null $expected): void {
    $this->assertSame($expected, $replacement->replace($value, ['7', 'Real', NULL]));
  }

  public static function dataProviderFixed(): \Iterator {
    yield 'keep' => [new Keep(), 'Real', 'Real'];
    yield 'keep, empty' => [new Keep(), '', ''];
    yield 'keep, bytes' => [new Keep(), "\x00\xFF", "\x00\xFF"];
    yield 'keep, boolean' => [new Keep(), FALSE, FALSE];
    yield 'null' => [new SetNull(), 'Real', NULL];
    yield 'null, empty' => [new SetNull(), '', NULL];
    yield 'text' => [new SetValue('New'), 'Real', 'New'];
    yield 'text, empty' => [new SetValue('New'), '', 'New'];
    yield 'number' => [new SetValue(5), 1.5, 5];
    yield 'template' => [new Template(['user+', 0, '@example.com']), 'Real', 'user+7@example.com'];
    yield 'template, empty' => [new Template(['user+', 0]), '', 'user+7'];
    yield 'template, column with NULL' => [new Template(['a', 2, 'b']), 'Real', 'ab'];
    yield 'random text, empty' => [new RandomizeText(), '', ''];
    yield 'random number, empty' => [new RandomizeNumber(), '', ''];
    yield 'random number, no digits' => [new RandomizeNumber(), 'none', 'none'];
    yield 'random number, boolean' => [new RandomizeNumber(), TRUE, TRUE];
    yield 'random email, empty' => [new RandomizeEmail(), '', ''];
  }

  #[DataProvider('dataProviderRandom')]
  public function testRandom(ReplacementInterface $replacement, string|int|float|bool $value, string $expected_pattern): void {
    $results = [];

    for ($i = 0; $i < 50; $i++) {
      $result = $replacement->replace($value, []);
      $this->assertSame(is_bool($value) ? 'string' : get_debug_type($value), get_debug_type($result));
      $results[] = is_scalar($result) ? (string) $result : '';
      $this->assertMatchesRegularExpression($expected_pattern, end($results));
    }

    $this->assertGreaterThan(1, count(array_unique($results)));
  }

  public static function dataProviderRandom(): \Iterator {
    yield 'text' => [new RandomizeText(), 'Real Secret', '/^[0-9a-z]{11}$/D'];
    yield 'text, short' => [new RandomizeText(), 'R', '/^[0-9a-z]{3}$/D'];
    yield 'text, short column' => [new RandomizeText(2), 'R', '/^[0-9a-z]{2}$/D'];
    yield 'text, characters' => [new RandomizeText(), 'žluťoučký', '/^[0-9a-z]{9}$/D'];
    yield 'text, bytes' => [new RandomizeText(PHP_INT_MAX, TRUE), 'žluťoučký', '/^[0-9a-z]{13}$/D'];
    yield 'text, malformed UTF-8' => [new RandomizeText(), "ab\xFFcd", '/^[0-9a-z]{5}$/D'];
    yield 'text, boolean' => [new RandomizeText(), TRUE, '/^[0-9a-z]{5}$/D'];
    yield 'email' => [new RandomizeEmail(), 'person@mail.example', '/^[0-9a-z]{6}@example\.(com|net|org)$/D'];
    yield 'email, no domain' => [new RandomizeEmail(), 'person', '/^[0-9a-z]{6}@example\.(com|net|org)$/D'];
    yield 'email, no name' => [new RandomizeEmail(), '@mail.example', '/^[0-9a-z]{3}@example\.(com|net|org)$/D'];
    yield 'email, long name in a short column' => [new RandomizeEmail(20), str_repeat('a', 30), '/^[0-9a-z]{8}@example\.(com|net|org)$/D'];
    yield 'number, text' => [new RandomizeNumber(), '+61 491 570 006', '/^\+\d\d \d{3} \d{3} \d{3}$/D'];
    yield 'number, digits of other scripts' => [new RandomizeNumber(), '+٦١ ४९१ ５７０', '/^\+\d\d \d{3} \d{3}$/D'];
    yield 'number, malformed UTF-8' => [new RandomizeNumber(), "\xFF123", '/^\xFF\d{3}$/D'];
    yield 'number, digits of other scripts in malformed UTF-8' => [new RandomizeNumber(), "\xFF٦١ é४\xE0५\xF0\u{1D7D8}7\xD9", '/^\xFF\d\d é\d\xE0\d\xF0\d\d\xD9$/D'];
    yield 'number, maximum' => [new RandomizeNumber('255'), '200', '/^([01]\d\d|2[0-4]\d|25[0-5])$/D'];
    yield 'number, negative' => [new RandomizeNumber('127'), '-100', '/^-(0\d\d|1[01]\d|12[0-7])$/D'];
    yield 'number, zeros at the start' => [new RandomizeNumber('4294967295'), '0000000042', '/^\d\d$/D'];
    yield 'number, zero' => [new RandomizeNumber('127'), '0', '/^\d$/D'];
    yield 'number, decimal below 1' => [new RandomizeNumber('0.99'), '0.50', '/^0\.\d\d$/D'];
    yield 'number, exponent' => [new RandomizeNumber('3.402823466E+38'), '1.5e+38', '/^[0-3]\.\de\+38$/D'];
    yield 'number, integer' => [new RandomizeNumber(), 4200, '/^\d{1,4}$/D'];
    yield 'number, largest integer' => [new RandomizeNumber(), PHP_INT_MAX, '/^\d{1,19}$/D'];
    yield 'number, float' => [new RandomizeNumber(), 12.5, '/^\d{1,2}(\.\d)?$/D'];
  }

  #[DataProvider('dataProviderTemplateParse')]
  public function testTemplateParse(string $text, ?array $expected): void {
    $this->assertSame($expected, Template::parse($text));
  }

  public static function dataProviderTemplateParse(): \Iterator {
    yield 'text' => ['text', [['text', FALSE]]];
    yield 'column' => ['{uid}', [['uid', TRUE]]];
    yield 'both' => ['user+{uid}@{host name}', [['user+', FALSE], ['uid', TRUE], ['@', FALSE], ['host name', TRUE]]];
    yield 'braces' => ['{{a}}', [['{a}', FALSE]]];
    yield 'column in braces' => ['{{{uid}}}', [['{', FALSE], ['uid', TRUE], ['}', FALSE]]];
    yield 'line break' => ["a\n{uid}", [["a\n", FALSE], ['uid', TRUE]]];
    yield 'open brace' => ['a{uid', NULL];
    yield 'closed brace' => ['uid}a', NULL];
    yield 'empty column' => ['a{}', NULL];
  }

  public function testFaker(): void {
    $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d$/D', (string) (new FakerValue('date', ['Y-m-d', '2005-12-31']))->replace('1980-01-01', []));
    $this->assertIsInt((new FakerValue('numberBetween', [1, 9]))->replace('', []));
    $this->assertContains((new FakerValue('randomElement', [['a', 1]]))->replace('', []), ['a', 1]);
    $this->assertStringContainsString('@', (string) (new FakerValue('safeEmail'))->replace('a', []));
  }

  #[RunInSeparateProcess]
  public function testFakerLoadsOtherProvidersOnlyWhenNeeded(): void {
    $this->assertMatchesRegularExpression('/^[a-z]{8}$/D', (string) (new FakerValue('regexify', ['[a-z]{8}']))->replace('a', []));
    $this->assertFalse(class_exists(Factory::class, FALSE));

    $this->assertStringContainsString('@', (string) (new FakerValue('safeEmail'))->replace('a', []));
    $this->assertTrue(class_exists(Factory::class, FALSE));
  }

  /**
   * Test that a formatter is refused.
   *
   * @param string $formatter
   *   The name of the formatter.
   * @param list<mixed> $arguments
   *   The arguments of the formatter.
   * @param string $expected_error
   *   The expected message.
   */
  #[DataProvider('dataProviderRefusedFormatter')]
  public function testRefusedFormatter(string $formatter, array $arguments, string $expected_error): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage($expected_error);

    new FakerValue($formatter, $arguments);
  }

  public static function dataProviderRefusedFormatter(): \Iterator {
    foreach (['file', 'FILE', 'image', 'filePath', 'biasedNumberBetween', 'format', 'optional', '__destruct', 'Faker\Core\File->filePath'] as $formatter) {
      yield $formatter => [$formatter, [], 'is not a formatter that can be used'];
    }

    yield 'unknown' => ['other', [], 'is unknown'];
    yield 'protected method' => ['callFormatWithMatches', [], 'is unknown'];
    yield 'private method of the base provider' => ['replaceWildcard', [], 'is unknown'];
    yield 'object' => ['dateTime', [], 'does not return a text or a number'];
    yield 'list' => ['words', [], 'does not return a text or a number'];
    yield 'item that is a list' => ['randomElement', [['a', 'b', 'c', 'd', []]], 'does not return a text or a number'];
    yield 'item that is nothing' => ['RANDOMELEMENT', [['a', 'b', 'c', 'd', NULL]], 'does not return a text or a number'];
    yield 'boolean' => ['boolean', [], 'does not return a text or a number'];
    yield 'wrong argument' => ['date', [[]], 'does not accept its arguments'];
  }

  public function testFakerWithOtherResult(): void {
    $replacement = new class('numerify') extends FakerValue {

      public function __construct(string $formatter) {
        parent::__construct($formatter);

        $this->callback = static fn(): null => NULL;
      }

    };

    $this->expectException(\UnexpectedValueException::class);
    $this->expectExceptionMessage('The Faker formatter "numerify" did not return a text or a number.');

    $replacement->replace('Real', []);
  }

}
