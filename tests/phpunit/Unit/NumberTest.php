<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Unit;

use AlexSkrypnyk\PhpunitHelpers\UnitTestCase;
use DrevOps\Sanitizer\Database\Number;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Unit test for comparing numbers in their text form.
 */
#[CoversClass(Number::class)]
final class NumberTest extends UnitTestCase {

  #[DataProvider('dataProviderNormalize')]
  public function testNormalize(string $number, string $expected): void {
    $this->assertSame($expected, Number::normalize($number));
  }

  public static function dataProviderNormalize(): \Iterator {
    yield 'integer' => ['15', '15'];
    yield 'zero' => ['0', '0'];
    yield 'negative zero' => ['-0.00', '0'];
    yield 'zeros at the start' => ['0007', '7'];
    yield 'zeros at the end' => ['10.500', '10.5'];
    yield 'only zeros after the point' => ['100.00', '100'];
    yield 'no digit before the point' => ['.5', '0.5'];
    yield 'plus sign' => ['+3', '3'];
    yield 'negative' => ['-3.10', '-3.1'];
    yield 'more digits than a float has' => ['18446744073709551615.10', '18446744073709551615.1'];
    yield 'exponent' => ['1e3', '1000'];
    yield 'large exponent' => ['1.5e30', '15' . str_repeat('0', 29)];
    yield 'exponent with more digits than a float has' => ['9007199254740993e0', '9007199254740993'];
    yield 'exponent inside the fraction' => ['-1.2345E+2', '-123.45'];
    yield 'negative exponent' => ['125e-2', '1.25'];
    yield 'negative exponent before the first digit' => ['1.5e-3', '0.0015'];
    yield 'exponent above the limit of a float' => ['1e309', '1' . str_repeat('0', 309)];
    yield 'zero with an exponent' => ['0e99', '0'];
    yield 'endless exponent' => ['1e999999999', '1' . str_repeat('0', 5000)];
    yield 'infinite' => ['INF', 'INF'];
  }

  #[DataProvider('dataProviderLongNumber')]
  public function testLongNumber(string $number, string $expected): void {
    $start = hrtime(TRUE);

    $this->assertSame($expected, Number::normalize($number));
    $this->assertLessThan(1, (hrtime(TRUE) - $start) / 1e9);
  }

  public static function dataProviderLongNumber(): \Iterator {
    $zeros = str_repeat('0', 300000);

    yield 'zeros in the fraction' => ['1.' . $zeros . '1', '1.' . $zeros . '1'];
    yield 'zeros at the end' => ['1.5' . $zeros, '1.5'];
    yield 'zeros at the start' => [$zeros . '1', '1'];
    yield 'not a number' => ['1.' . $zeros . 'x', '1.' . $zeros . 'x'];
  }

  #[DataProvider('dataProviderIsGreater')]
  public function testIsGreater(string $number, string $other, bool $expected): void {
    $this->assertSame($expected, Number::isGreater($number, $other));
  }

  public static function dataProviderIsGreater(): \Iterator {
    yield 'greater' => ['128', '127', TRUE];
    yield 'equal' => ['127', '127', FALSE];
    yield 'less' => ['126', '127', FALSE];
    yield 'more digits' => ['1000', '999', TRUE];
    yield 'fewer digits' => ['99', '100', FALSE];
    yield 'largest integer' => ['18446744073709551616', '18446744073709551615', TRUE];
    yield 'greater fraction' => ['9.5', '9.45', TRUE];
    yield 'less fraction' => ['9.45', '9.5', FALSE];
    yield 'fraction above an integer' => ['9.1', '9', TRUE];
    yield 'exponent' => ['4e38', '3.4e38', TRUE];
    yield 'exponent and digits' => ['9007199254740993', '9007199254740992e0', TRUE];
  }

}
