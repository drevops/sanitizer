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
   * The highest number of a "FLOAT" column.
   */
  protected const string MAX_FLOAT = '3.402823466E+38';

  /**
   * The first and the last "TIMESTAMP" that every supported server can store.
   *
   * They are in UTC, the time zone of the dump.
   */
  protected const array TIMESTAMPS = ['1970-01-01 00:00:01', '2038-01-19 03:14:07'];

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
      'datetime', 'timestamp' => $this->getDateTimeProblem($column, $value),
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

    preg_match('/\((\d+)(?:,(\d+))?\)/', $column->definition, $matches);
    $size = (int) ($matches[1] ?? 0);
    $scale = (int) ($matches[2] ?? 0);

    if ($this->hasFixedScale($column)) {
      $max = rtrim('0' . str_repeat('9', max($size, 1) - $scale) . '.' . str_repeat('9', $scale), '.');

      return $column->dataType === 'float' && Number::isGreater($max, static::MAX_FLOAT) ? static::MAX_FLOAT : $max;
    }

    return match ($column->dataType) {
      'bit' => $size >= 64 ? static::INTEGERS['bigint'][1] : (string) (PHP_INT_MAX >> (63 - max($size, 1))),
      'float' => static::MAX_FLOAT,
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

    $max = $this->getMaxNumber($column);

    if ($this->hasFixedScale($column) && $max !== static::MAX_FLOAT) {
      // The server rounds to the digits that the column has. From this number,
      // the result has 1 digit too many.
      $limit = $max . (str_contains($max, '.') ? '5' : '.5');

      return Number::isGreater($limit, $size) ? NULL : 'is out of the range of the column';
    }

    $is_lowest = $is_negative && isset(static::INTEGERS[$column->dataType]) && $size === substr_replace($max, (string) ((int) substr($max, -1) + 1), -1);

    return Number::isGreater($size, $max) && !$is_lowest ? 'is out of the range of the column' : NULL;
  }

  /**
   * Check if a number column has a fixed number of digits after the point.
   */
  protected function hasFixedScale(Column $column): bool {
    return $column->dataType === 'decimal' || preg_match('/^(float|double)\(\d+,\d+\)/i', $column->definition) === 1;
  }

  /**
   * Find out why a value doesn't fit a "DATETIME" or "TIMESTAMP" column.
   */
  protected function getDateTimeProblem(Column $column, string $value): ?string {
    if (!$this->isDateTime($value)) {
      return 'is not a date and time such as "2026-12-31 23:59:59"';
    }

    if ($column->dataType === 'datetime' || str_starts_with($value, '0000-00-00')) {
      return NULL;
    }

    [$first, $last] = static::TIMESTAMPS;
    $seconds = substr(strtr($value, 'T', ' '), 0, 19);

    return $seconds < $first || $seconds > $last ? 'is out of the range of the column' : NULL;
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
    $known = array_map(static fn(string $member): string => strtr($member, ["''" => "'", '\\\\' => '\\']), $matches[1]);

    if (!$column->isCaseSensitive()) {
      $known = array_map(mb_strtolower(...), $known);
      $members = array_map(mb_strtolower(...), $members);
    }

    return array_all($members, static fn(string $member): bool => in_array($member, $known, TRUE));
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
