<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Replacement;

use DrevOps\Sanitizer\Database\Number;
use Random\Engine\Xoshiro256StarStar;
use Random\Randomizer;

/**
 * Writes a random digit for each digit, and keeps everything else.
 */
class RandomizeNumber implements ReplacementInterface {

  /**
   * Gives the random digits.
   */
  protected Randomizer $randomizer;

  /**
   * Create a replacement.
   *
   * @param string|null $max
   *   The highest number of a number column, without a sign. NULL for a column
   *   of text.
   */
  public function __construct(protected ?string $max = NULL) {
    $this->randomizer = new Randomizer(new Xoshiro256StarStar());
  }

  /**
   * {@inheritdoc}
   */
  public function replace(string|int|float|bool $value, array $row): string|int|float|bool {
    if (is_bool($value)) {
      return $value;
    }

    if (is_int($value)) {
      return (int) $this->replaceNumber((string) $value, (string) PHP_INT_MAX);
    }

    if (is_float($value)) {
      return (float) $this->replaceNumber(Number::format($value), Number::format(PHP_FLOAT_MAX));
    }

    return $this->max === NULL ? $this->replaceDigits($value) : $this->replaceNumber($value, $this->max);
  }

  /**
   * Replace the digits of a number, so that the result is not above a limit.
   *
   * @param string $value
   *   The number.
   * @param string $max
   *   The limit, without a sign.
   */
  protected function replaceNumber(string $value, string $max): string {
    // Another exponent would make a very different number. Each zero at the
    // start would become a digit, and a "ZEROFILL" column has many of them.
    if (preg_match('/^(-?)(\d[\d.]*+)(e[+-]?\d+)?$/iD', $value, $matches) !== 1) {
      return $this->replaceDigits($value);
    }

    $digits = ltrim($matches[2], '0');
    $digits = $digits === '' || $digits[0] === '.' ? '0' . $digits : $digits;

    do {
      $number = $this->replaceDigits($digits) . ($matches[3] ?? '');
    } while (Number::isGreater($number, $max));

    return $matches[1] . $number;
  }

  /**
   * Replace each digit of a text, in any script.
   */
  protected function replaceDigits(string $value): string {
    $randomize = fn(array $matches): string => $this->randomizer->getBytesFromString('0123456789', max(1, mb_strlen($matches[0], 'UTF-8')));

    // Bytes that are not valid UTF-8 can only be searched for ASCII digits.
    return preg_replace_callback('/\p{Nd}+/u', $randomize, $value) ?? (string) preg_replace_callback('/[0-9]+/', $randomize, $value);
  }

}
