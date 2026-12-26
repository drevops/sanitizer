<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Dump;

/**
 * A table of the source database.
 */
readonly class Table {

  /**
   * The columns that a dump has values for, in the order of the row values.
   *
   * The server refuses a value for a generated column.
   *
   * @var list<\DrevOps\Sanitizer\Database\Dump\Column>
   */
  public array $columns;

  /**
   * The names of the generated columns.
   *
   * @var list<string>
   */
  public array $generatedColumns;

  /**
   * Create a table.
   *
   * @param string $name
   *   The name of the table.
   * @param string $statement
   *   The SQL statement that creates the table.
   * @param list<\DrevOps\Sanitizer\Database\Dump\Column> $columns
   *   All columns of the table.
   * @param list<\DrevOps\Sanitizer\Database\Dump\ForeignKey> $foreignKeys
   *   The foreign keys that point to other tables or to the same one.
   */
  public function __construct(
    public string $name,
    public string $statement,
    array $columns,
    public array $foreignKeys = [],
  ) {
    $this->columns = array_values(array_filter($columns, static fn(Column $column): bool => !$column->isGenerated));
    $this->generatedColumns = array_column(array_filter($columns, static fn(Column $column): bool => $column->isGenerated), 'name');
  }

  /**
   * Get the names of all columns, the generated ones last.
   *
   * @return list<string>
   *   The names.
   */
  public function getColumnNames(): array {
    return [...array_column($this->columns, 'name'), ...$this->generatedColumns];
  }

  /**
   * Check if the table has a column, also a generated one.
   */
  public function hasColumn(string $name): bool {
    return array_any($this->getColumnNames(), static fn(string $column): bool => Column::isSameName($column, $name));
  }

}
