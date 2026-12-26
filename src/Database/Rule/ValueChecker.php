<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Rule;

use DrevOps\Sanitizer\Database\Dump\Column;
use DrevOps\Sanitizer\Database\Dump\ColumnType;
use DrevOps\Sanitizer\Database\Number;

/**
 * Checks if a value fits a column.
 *
 * A dump is loaded without the strict SQL mode, so the server would change a
 * value that doesn't fit and report no error.
 */
class ValueChecker {

  /**
   * The highest numbers of the integer types, signed and unsigned.
   */
  protected const array INTEGERS = [
    'tinyint' => ['127', '255'],
    'smallint' => ['32767', '65535'],
    'mediumint' => ['8388607', '16777215'],
    'int' => ['2147483647', '4294967295'],
    'bigint' => ['9223372036854775807', '18446744073709551615'],
  ];

  /**
   * Find out why a value doesn't fit a column.
   *
   * @return string|null
   *   The end of a sentence about the value, or NULL when it fits. Types that
   *   are not known here are not checked.
   */
  public function getProblem(Column $column, string $value): ?string {
    if ($column->maxLength !== NULL && ($column->isText() || $column->isBytes())) {
      // The number of bytes is never less than the number of characters.
      $is_long = strlen($value) > $column->maxLength && (!$column->isCharacterLimited() || mb_strlen($value, 'UTF-8') > $column->maxLength);

      return $is_long ? 'is too long for the column' : NULL;
    }

    if ($column->type === ColumnType::Number) {
      return $this->getNumberProblem($column, $value);
    }

    return match ($column->dataType) {
      'json' => json_validate($value) ? NULL : 'is not valid JSON',
      'enum' => $this->hasMembers($column, [$value]) ? NULL : 'is not in the list of the column',
      'set' => $value === '' || $this->hasMembers($column, explode(',', $value)) ? NULL : 'is not in the list of the column',
      'date' => $this->isDate($value) ? NULL : 'is not a date such as "2026-12-31"',
      'datetime', 'timestamp' => $this->isDateTime($value) ? NULL : 'is not a date and time such as "2026-12-31 23:59:59"',
      'time' => preg_match('/^-?\d{1,3}:[0-5]\d(:[0-5]\d(\.\d{1,6})?)?$/D', $value) === 1 && abs((int) $value) <= 838 ? NULL : 'is not a time such as "23:59:59"',
      'year' => preg_match('/^\d{1,4}$/D', $value) === 1 && ((int) $value === 0 || ((int) $value >= 1901 && (int) $value <= 2155)) ? NULL : 'is not a year from 1901 to 2155',
      default => NULL,
    };
  }

  /**
   * Get the highest number that a number column can have.
   */
  public function getMaxNumber(Column $column): string {
    $is_unsigned = str_contains($column->definition, 'unsigned');

    if (isset(static::INTEGERS[$column->dataType])) {
      return static::INTEGERS[$column->dataType][(int) $is_unsigned];
    }

    [$size, $scale] = preg_match('/\((\d+)(?:,(\d+))?\)/', $column->definition, $matches) === 1 ? [(int) $matches[1], (int) ($matches[2] ?? 0)] : [0, 0];

    return match ($column->dataType) {
      'bit' => $size >= 64 ? static::INTEGERS['bigint'][1] : (string) ((1 << max($size, 1)) - 1),
      'decimal' => rtrim('0' . str_repeat('9', max($size, 1) - $scale) . '.' . str_repeat('9', $scale), '.'),
      'float' => '3.402823466E+38',
      default => Number::format(PHP_FLOAT_MAX),
    };
  }

  /**
   * Find out why a value doesn't fit a number column.
   */
  protected function getNumberProblem(Column $column, string $value): ?string {
    if (!is_numeric($value)) {
      return 'is not a number';
    }

    $number = Number::normalize($value);
    $is_negative = str_starts_with($number, '-');
    $size = ltrim($number, '-');

    if (($column->dataType === 'bit' || isset(static::INTEGERS[$column->dataType])) && !ctype_digit($size)) {
      return 'is not a whole number';
    }

    if ($is_negative && ($column->dataType === 'bit' || str_contains($column->definition, 'unsigned'))) {
      return 'is out of the range of the column';
    }

    // The server rounds the digits after the last one that a decimal has.
    $max = $this->getMaxNumber($column);
    $size = $column->dataType === 'decimal' ? explode('.', $size)[0] : $size;
    $is_lowest = $is_negative && isset(static::INTEGERS[$column->dataType]) && $size === substr_replace($max, (string) ((int) substr($max, -1) + 1), -1);

    return Number::isGreater($size, $max) && !$is_lowest ? 'is out of the range of the column' : NULL;
  }

  /**
   * Check if the list of a column has all of the members.
   *
   * @param \DrevOps\Sanitizer\Database\Dump\Column $column
   *   An "ENUM" or "SET" column.
   * @param list<string> $members
   *   The members.
   */
  protected function hasMembers(Column $column, array $members): bool {
    preg_match_all("/'((?:[^']|'')*)'/", $column->definition, $matches);
    $known = array_map(static fn(string $member): string => mb_strtolower(strtr($member, ["''" => "'", '\\\\' => '\\']), 'UTF-8'), $matches[1]);

    return array_all($members, static fn(string $member): bool => in_array(mb_strtolower($member, 'UTF-8'), $known, TRUE));
  }

  /**
   * Check if a text is a date.
   */
  protected function isDate(string $value): bool {
    return $value === '0000-00-00' || (preg_match('/^(\d{4})-(\d\d)-(\d\d)$/D', $value, $matches) === 1 && checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1]));
  }

  /**
   * Check if a text is a date, with or without a time.
   */
  protected function isDateTime(string $value): bool {
    [$date, $time] = preg_split('/[ T]/', $value, 2) + [1 => '00:00:00'];

    return $this->isDate($date) && preg_match('/^([01]\d|2[0-3]):[0-5]\d(:[0-5]\d(\.\d{1,6})?)?$/D', $time) === 1;
  }

}
