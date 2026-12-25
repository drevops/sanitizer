<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Dump;

/**
 * A trigger of the source database.
 */
readonly class Trigger {

  /**
   * Create a trigger.
   *
   * @param string $table
   *   The name of the table that the trigger belongs to.
   * @param string $statement
   *   The SQL statement that creates the trigger.
   * @param string $sqlMode
   *   The SQL mode that the statements of the trigger run in.
   * @param string $collation
   *   The collation of the connection that created the trigger. It decides how
   *   the trigger compares texts.
   */
  public function __construct(
    public string $table,
    public string $statement,
    public string $sqlMode,
    public string $collation,
  ) {}

}
