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
    yield 'very large' => ['1.5e30', '1.5E+30'];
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
  }

}
