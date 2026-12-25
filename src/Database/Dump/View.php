<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Dump;

/**
 * A view of the source database.
 */
readonly class View {

  /**
   * Create a view.
   *
   * @param string $name
   *   The name of the view.
   * @param string $statement
   *   The SQL statement that creates the view.
   * @param string $collation
   *   The collation of the connection that created the view. It decides how
   *   the view compares texts.
   * @param non-empty-list<string> $columns
   *   The names of the columns.
   */
  public function __construct(
    public string $name,
    public string $statement,
    public string $collation,
    public array $columns,
  ) {}

}
