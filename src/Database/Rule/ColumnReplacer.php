<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Rule;

use DrevOps\Sanitizer\Database\Dump\Column;
use DrevOps\Sanitizer\Database\ExportException;
use DrevOps\Sanitizer\Database\Number;
use DrevOps\Sanitizer\Database\Replacement\StructuredData;

/**
 * Replaces the values of 1 column.
 */
class ColumnReplacer {

  /**
   * Create a replacer.
   *
   * @param string $table
   *   The name of the table, for the messages.
   * @param \DrevOps\Sanitizer\Database\Dump\Column $column
   *   The column.
   * @param list<\DrevOps\Sanitizer\Database\Rule\ReplacementCase> $cases
   *   The cases. The first one that matches a row is used.
   * @param \DrevOps\Sanitizer\Database\Rule\ValueChecker $checker
   *   Checks the results.
   */
  public function __construct(protected string $table, public readonly Column $column, protected array $cases, protected ValueChecker $checker = new ValueChecker()) {}

  /**
   * Replace a value.
   *
   * @param string $value
   *   The real value.
   * @param list<string|null> $row
   *   The real values of the row.
   *
   * @throws \DrevOps\Sanitizer\Database\ExportException
   *   When the new value doesn't fit the column.
   */
  public function replace(string $value, array $row): ?string {
    foreach ($this->cases as $case) {
      if (!$case->matches($row)) {
        continue;
      }

      try {
        $result = $case->replacement->replace($value, $row);
      }
      catch (\UnexpectedValueException $exception) {
        throw new ExportException(sprintf('The rule for "%s.%s" failed: %s', $this->table, $this->column->name, $exception->getMessage()), 0, $exception);
      }

      if ($result === NULL) {
        return NULL;
      }

      $result = is_float($result) ? Number::format($result) : (string) $result;
      $problem = $case->isChecked ? $this->checker->getProblem($this->column, $result) : NULL;

      if ($problem !== NULL) {
        throw new ExportException(sprintf('The rule for "%s.%s" gives a value that %s.', $this->table, $this->column->name, $problem));
      }

      return $result;
    }

    throw new \LogicException(sprintf('No rule for "%s.%s" fits a row.', $this->table, $this->column->name));
  }

  /**
   * Get the replacements for values inside JSON and serialized PHP.
   *
   * @return list<\DrevOps\Sanitizer\Database\Replacement\StructuredData>
   *   The replacements.
   */
  public function getStructuredData(): array {
    return array_values(array_filter(array_column($this->cases, 'replacement'), static fn(object $replacement): bool => $replacement instanceof StructuredData));
  }

}
