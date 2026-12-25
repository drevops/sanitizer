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
  }

}
