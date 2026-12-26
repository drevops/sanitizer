<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Dump;

use DrevOps\Sanitizer\Database\ExportException;

/**
 * Reads the rows of a table one by one.
 */
class RowReader {

  public function __construct(protected Connection $connection) {}

  /**
   * Read the rows of a table.
   *
   * The connection can't run another query until the last row is read.
   *
   * @param \DrevOps\Sanitizer\Database\Dump\Table $table
   *   The table.
   * @param string|null $condition
   *   The SQL condition for the rows, or NULL to read all of them.
   *
   * @return \Generator<int, list<string|null>>
   *   The rows. The values are in the order of the columns of the table.
   *
   * @throws \DrevOps\Sanitizer\Database\ExportException
   *   When the server can't use the condition for a row.
   */
  public function read(Table $table, ?string $condition = NULL): \Generator {
    $this->connection->execute('SAVEPOINT before_table');

    try {
      $statement = $this->connection->stream(static::createQuery($table, $condition));

      /** @var list<string|null> $row */
      foreach ($statement as $row) {
        yield $row;
      }

      $statement->closeCursor();
    }
    catch (\PDOException $exception) {
      // The message about a value that a function can't use has the value.
      throw $condition === NULL ? $exception : new ExportException(sprintf('Reading the table "%s" with its "where" failed with the server error %s.', $table->name, $exception->errorInfo[1] ?? $exception->getCode()));
    }

    // The transaction locks the structure of each table that it reads. This
    // releases the lock and keeps the snapshot, so the site can truncate or
    // alter the table during the rest of the export.
    $this->connection->execute('ROLLBACK TO SAVEPOINT before_table');
  }

  /**
   * Create the query for the rows of a table.
   */
  public static function createQuery(Table $table, ?string $condition): string {
    $query = sprintf('SELECT %s FROM %s', Identifier::quoteList(array_column($table->columns, 'name')), Identifier::quote($table->name));

    // The line break ends a comment at the end of the condition.
    return $condition === NULL ? $query : $query . ' WHERE (' . $condition . "\n)";
  }

}
