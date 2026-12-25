<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Dump;

/**
 * Reads the rows of a table one by one.
 */
class RowReader {

  public function __construct(protected Connection $connection) {}

  /**
   * Read all rows of a table.
   *
   * The connection can't run another query until the last row is read.
   *
   * @return \Generator<int, list<string|null>>
   *   The rows. The values are in the order of the columns of the table.
   */
  public function read(Table $table): \Generator {
    $this->connection->execute('SAVEPOINT before_table');
    $statement = $this->connection->stream(sprintf('SELECT %s FROM %s', Identifier::quoteList(array_column($table->columns, 'name')), Identifier::quote($table->name)));

    /** @var list<string|null> $row */
    foreach ($statement as $row) {
      yield $row;
    }

    $statement->closeCursor();

    // The transaction locks the structure of each table that it reads. This
    // releases the lock and keeps the snapshot, so the site can truncate or
    // alter the table during the rest of the export.
    $this->connection->execute('ROLLBACK TO SAVEPOINT before_table');
  }

}
