<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database;

/**
 * Compares numbers in their text form.
 *
 * PHP has no exact type for the largest "BIGINT" and "DECIMAL" values.
 */
class Number {

  /**
   * Write a float with all of its digits.
   */
  public static function format(float $value): string {
    // A cast to a string rounds to the "precision" setting of PHP.
    return var_export($value, TRUE);
  }

  /**
   * Write a number in the only form that equal numbers share.
   *
   * @param string $number
   *   A numeric string.
   */
  public static function normalize(string $number): string {
    if (preg_match('/^\s*([+-]?)0*(\d*)(?:\.(\d*?)0*)?\s*$/D', $number, $matches) !== 1) {
      $number = static::format((float) $number);

      // This form still has an exponent only when the number is very large or
      // very small, and then the float decides.
      return stripos($number, 'e') === FALSE ? static::normalize($number) : $number;
    }

    $fraction = $matches[3] ?? '';
    $number = ($matches[2] === '' ? '0' : $matches[2]) . ($fraction === '' ? '' : '.' . $fraction);

    return $matches[1] === '-' && $number !== '0' ? '-' . $number : $number;
  }

  /**
   * Check if a number without a sign is greater than another one.
   */
  public static function isGreater(string $number, string $other): bool {
    if (stripos($number . $other, 'e') !== FALSE) {
      return (float) $number > (float) $other;
    }

    [$integer, $fraction] = explode('.', static::normalize($number)) + [1 => ''];
    [$other_integer, $other_fraction] = explode('.', static::normalize($other)) + [1 => ''];

    $order = strlen($integer) <=> strlen($other_integer) ?: strcmp($integer, $other_integer) ?: strcmp($fraction, $other_fraction);

    return $order > 0;
  }

}
