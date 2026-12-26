<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Rule;

use DrevOps\Sanitizer\Database\Dump\Column;
use DrevOps\Sanitizer\Database\Dump\TableMode;

/**
 * The rules under 1 table name or pattern of the configuration.
 */
readonly class TableEntry {

  /**
   * Create an entry.
   *
   * @param string $pattern
   *   The name of a table, or a pattern where "*" stands for any characters.
   * @param \DrevOps\Sanitizer\Database\Dump\TableMode|null $mode
   *   What the dump has of the table, or NULL when the entry doesn't say.
   * @param string|null $where
   *   The SQL condition for the rows, or NULL when the entry doesn't say.
   * @param array<array-key, list<\DrevOps\Sanitizer\Database\Rule\Rule>> $columns
   *   The rules, keyed by column. The first one that fits a row is used, and
   *   the last one fits every row.
   */
  public function __construct(
    public string $pattern,
    public ?TableMode $mode = NULL,
    public ?string $where = NULL,
    public array $columns = [],
  ) {}

  /**
   * Check if the entry is for more than the table with its exact name.
   */
  public function isPattern(): bool {
    return str_contains($this->pattern, '*');
  }

  /**
   * Get the rules of a column.
   *
   * @return list<\DrevOps\Sanitizer\Database\Rule\Rule>|null
   *   The rules, or NULL when the entry has none. A name with the same case as
   *   the column wins over another one.
   */
  public function getRules(string $column): ?array {
    return $this->columns[$column] ?? array_find($this->columns, static fn(array $rules, int|string $name): bool => Column::isSameName((string) $name, $column));
  }

  /**
   * Check if the entry is for a table.
   */
  public function matches(string $table): bool {
    if (!$this->isPattern()) {
      return $this->pattern === $table;
    }

    $parts = array_map(static fn(string $part): string => preg_quote($part, '/'), explode('*', $this->pattern));

    return preg_match('/^' . implode('.*', $parts) . '$/sD', $table) === 1;
  }

}
