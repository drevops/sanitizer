<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Dump;

/**
 * A foreign key of a table.
 */
readonly class ForeignKey {

  /**
   * Create a foreign key.
   *
   * @param string $name
   *   The name of the constraint.
   * @param string $referencedTable
   *   The name of the table that the key points to.
   * @param array<array-key, string> $columns
   *   The columns that the key points to, keyed by the column of the table.
   */
  public function __construct(
    public string $name,
    public string $referencedTable,
    public array $columns,
  ) {}

}
