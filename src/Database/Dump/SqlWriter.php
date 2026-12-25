<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Dump;

/**
 * Writes the parts of a dump as SQL.
 *
 * The comments never have a name from the database. A line break in a name
 * would end the comment, and the rest of the name would run as SQL.
 */
class SqlWriter {

  /**
   * The length of an "INSERT" statement, in bytes.
   *
   * A longer row gets a statement of its own.
   */
  protected const int INSERT_LENGTH = 1_000_000;

  /**
   * Session variables that the dump sets while it is loaded.
   */
  protected const array VARIABLES = [
    'time_zone' => "'" . Connection::TIME_ZONE . "'",
    'sql_mode' => "'" . Connection::SQL_MODE . "'",
    'sql_notes' => '0',
    'unique_checks' => '0',
    'foreign_key_checks' => '0',
    'autocommit' => '0',
  ];

  /**
   * Session variables that "SET NAMES" sets.
   */
  protected const array NAMES_VARIABLES = ['character_set_client', 'character_set_results', 'collation_connection'];

  /**
   * Matches the definer at the start of a "CREATE" statement.
   *
   * MariaDB uses double quotes in a trigger that was created in the
   * "ANSI_QUOTES" mode. A MariaDB role has no host.
   */
  protected const string DEFINER = '/^(CREATE\s+(?:OR\s+REPLACE\s+)?(?:ALGORITHM=\w+\s+)?)DEFINER=(?<name>`(?:[^`]|``)*+`|"(?:[^"]|"")*+")(?:@(?&name))?\s+/i';

  /**
   * Create a writer.
   *
   * @param resource $stream
   *   The open stream to write to.
   * @param \Closure(string): (string|false) $quote
   *   Quotes a value for the SQL mode and character set of the connection.
   */
  public function __construct(protected mixed $stream, protected \Closure $quote) {}

  /**
   * Write the start of the dump.
   */
  public function writeHeader(): void {
    $variables = [...static::NAMES_VARIABLES, ...array_keys(static::VARIABLES)];

    $this->write("-- Sanitizer database dump\n\n");
    $this->write('SET ' . implode(', ', array_map(static fn(string $name): string => sprintf('@old_%1$s = @@%1$s', $name), $variables)) . ";\n");
    $this->write('SET NAMES ' . Connection::CHARACTER_SET . ";\n");
    $this->write('SET ' . implode(', ', array_map(static fn(string $name, string $value): string => $name . ' = ' . $value, array_keys(static::VARIABLES), static::VARIABLES)) . ";\n\n");
  }

  /**
   * Write the end of the dump.
   */
  public function writeFooter(): void {
    $variables = [...static::NAMES_VARIABLES, ...array_keys(static::VARIABLES)];

    $this->write("COMMIT;\n");
    $this->write('SET ' . implode(', ', array_map(static fn(string $name): string => sprintf('%1$s = @old_%1$s', $name), $variables)) . ";\n\n");
    $this->write('-- Dump completed on: ' . date('r') . "\n");
  }

  /**
   * Write the structure of a table.
   */
  public function writeTable(Table $table): void {
    $this->write($table->statement . ";\n\n");
  }

  /**
   * Write the rows of a table.
   *
   * @param \DrevOps\Sanitizer\Database\Dump\Table $table
   *   The table.
   * @param iterable<list<string|null>> $rows
   *   The rows. The values are in the order of the columns of the table.
   */
  public function writeRows(Table $table, iterable $rows): void {
    $types = array_column($table->columns, 'type');
    $name = Identifier::quote($table->name);
    $insert = sprintf('INSERT INTO %s (%s) VALUES ', $name, Identifier::quoteList(array_column($table->columns, 'name')));
    $quote = $this->quote;
    $statement = '';
    $is_started = FALSE;

    foreach ($rows as $row) {
      $values = '';

      // This runs for every value of the database. Appending to 1 string is
      // faster than joining an array.
      foreach ($row as $index => $value) {
        if ($value === NULL) {
          $values .= ',NULL';
        }
        // A number is written without quotes, so anything else in its column
        // has to be quoted.
        elseif ($types[$index] === ColumnType::Number && is_numeric($value)) {
          $values .= ',' . $value;
        }
        elseif ($types[$index] === ColumnType::Binary && $value !== '') {
          $values .= ',0x' . bin2hex($value);
        }
        else {
          $values .= ',' . $quote($value);
        }
      }

      $values[0] = '(';
      $values .= ')';

      if (!$is_started) {
        // Only tables without transactions, such as MyISAM ones, load faster
        // with these. "ALTER TABLE" also commits.
        $this->write(sprintf("LOCK TABLES %1\$s WRITE;\nALTER TABLE %1\$s DISABLE KEYS;\n", $name));
        $is_started = TRUE;
      }

      if ($statement === '') {
        $statement = $insert . $values;
      }
      elseif (strlen($statement) + strlen($values) < static::INSERT_LENGTH) {
        $statement .= ',' . $values;
      }
      else {
        $this->write($statement . ";\n");
        $statement = $insert . $values;
      }
    }

    if ($is_started) {
      $this->write(sprintf("%s;\nALTER TABLE %s ENABLE KEYS;\nUNLOCK TABLES;\n\n", $statement, $name));
    }
  }

  /**
   * Write a trigger.
   *
   * No value can follow a trigger before its SQL mode ends.
   */
  public function writeTrigger(Trigger $trigger): void {
    $this->write(sprintf("SET sql_mode = '%s', collation_connection = '%s';\n", $trigger->sqlMode, $trigger->collation));
    // A comment at the end of the statement would hide a delimiter on its line.
    $this->write("DELIMITER ;;\n" . $this->removeDefiner($trigger->statement) . "\n;;\nDELIMITER ;\n");
    $this->write(sprintf("SET sql_mode = '%s';\n\n", Connection::SQL_MODE));
  }

  /**
   * Write views that can use each other in any order.
   *
   * @param list<\DrevOps\Sanitizer\Database\Dump\View> $views
   *   The views.
   */
  public function writeViews(array $views): void {
    $views = $this->sortViews($views);

    // The server refuses a view of a view that doesn't exist yet. If the order
    // is wrong, these with the same columns take the place of the missing ones.
    foreach ($views as $view) {
      $this->write(sprintf("CREATE VIEW %s AS SELECT %s;\n", Identifier::quote($view->name), implode(', ', array_map(static fn(string $column): string => '1 AS ' . Identifier::quote($column), $view->columns))));
    }

    foreach ($views as $view) {
      $this->write(sprintf("\nDROP VIEW %s;\nSET collation_connection = '%s';\n%s;\n", Identifier::quote($view->name), $view->collation, $this->removeDefiner($view->statement)));
    }

    $this->write("\n");
  }

  /**
   * Sort views, so that each one comes after the views that it uses.
   *
   * MariaDB has no list of what a view uses, so this searches the statements.
   * A "WITH CHECK OPTION" view needs the real view that it uses, because the
   * server can't update a view of constants.
   *
   * @param list<\DrevOps\Sanitizer\Database\Dump\View> $views
   *   The views.
   *
   * @return list<\DrevOps\Sanitizer\Database\Dump\View>
   *   The sorted views.
   */
  protected function sortViews(array $views): array {
    $sorted = [];
    $visited = [];

    $visit = static function (View $view) use (&$visit, &$sorted, &$visited, $views): void {
      if (isset($visited[$view->name])) {
        return;
      }

      $visited[$view->name] = TRUE;

      foreach ($views as $other) {
        // After "AS" or a dot, the name is one of a column.
        if (preg_match('/(?<!\bas )(?<!\.)' . preg_quote(Identifier::quote($other->name), '/') . '/i', $view->statement) === 1) {
          $visit($other);
        }
      }

      $sorted[] = $view;
    };

    array_walk($views, static fn(View $view) => $visit($view));

    return $sorted;
  }

  /**
   * Remove the definer, a user that the target server may not have.
   */
  protected function removeDefiner(string $statement): string {
    return (string) preg_replace(static::DEFINER, '$1', $statement);
  }

  /**
   * Write SQL to the stream.
   */
  protected function write(string $sql): void {
    if (fwrite($this->stream, $sql) !== strlen($sql)) {
      throw new \RuntimeException('Writing the dump failed.');
    }
  }

}
