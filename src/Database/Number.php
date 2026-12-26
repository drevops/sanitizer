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
   * The highest exponent, with or without a sign, that is written as digits.
   *
   * The exponents of PHP and of the server end far below it.
   */
  protected const int MAX_EXPONENT = 5000;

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
    // The possessive quantifiers keep the time linear for a very long number.
    if (preg_match('/^\s*+([+-]?)(\d*+)\.?(\d*+)e([+-]?\d++)\s*+$/iD', $number, $matches) === 1) {
      $number = static::moveDecimalPoint($matches[2], $matches[3], (int) $matches[4]);
      $number = $matches[1] . $number;
    }

    if (preg_match('/^\s*+([+-]?)0*+(\d*+)(?:\.(\d*+))?\s*+$/D', $number, $matches) !== 1) {
      return $number;
    }

    $fraction = rtrim($matches[3] ?? '', '0');
    $number = ($matches[2] === '' ? '0' : $matches[2]) . ($fraction === '' ? '' : '.' . $fraction);

    return $matches[1] === '-' && $number !== '0' ? '-' . $number : $number;
  }

  /**
   * Check if a number without a sign is greater than another one.
   */
  public static function isGreater(string $number, string $other): bool {
    [$integer, $fraction] = explode('.', static::normalize($number)) + [1 => ''];
    [$other_integer, $other_fraction] = explode('.', static::normalize($other)) + [1 => ''];

    $order = strlen($integer) <=> strlen($other_integer) ?: strcmp($integer, $other_integer) ?: strcmp($fraction, $other_fraction);

    return $order > 0;
  }

  /**
   * Write a number with an exponent as digits.
   *
   * @param string $integer
   *   The digits before the decimal point.
   * @param string $fraction
   *   The digits after it.
   * @param int $exponent
   *   The exponent.
   */
  protected static function moveDecimalPoint(string $integer, string $fraction, int $exponent): string {
    $exponent = max(min($exponent, static::MAX_EXPONENT), -static::MAX_EXPONENT);

    if ($exponent < 0) {
      $integer = str_pad($integer, -$exponent, '0', STR_PAD_LEFT);

      return substr($integer, 0, $exponent) . '.' . substr($integer, $exponent) . $fraction;
    }

    $fraction = str_pad($fraction, $exponent, '0');

    return $integer . substr($fraction, 0, $exponent) . '.' . substr($fraction, $exponent);
  }

}
