<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Dump;

/**
 * A column of a table.
 */
readonly class Column {

  public function __construct(
    public string $name,
    public ColumnType $type,
    public bool $isGenerated = FALSE,
  ) {}

}
