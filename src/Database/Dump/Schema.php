<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Dump;

use DrevOps\Sanitizer\Database\ExportException;

/**
 * The structure of the source database.
 *
 * MariaDB sequences and system-versioned tables, procedures, functions and
 * events are not in it. The server hides the triggers from a user without the
 * "TRIGGER" privilege.
 */
readonly class Schema {

  /**
   * Create a schema.
   *
   * @param list<\DrevOps\Sanitizer\Database\Dump\Table> $tables
   *   The tables, sorted by name.
   * @param list<\DrevOps\Sanitizer\Database\Dump\View> $views
   *   The views, sorted by name.
   * @param list<\DrevOps\Sanitizer\Database\Dump\Trigger> $triggers
   *   The triggers. The ones for the same event are in the order they run in.
   */
  public function __construct(
    public array $tables,
    public array $views = [],
    public array $triggers = [],
  ) {}

  /**
   * Read the structure of the connected database.
   *
   * @throws \DrevOps\Sanitizer\Database\ExportException
   *   When the server refuses to show a part of the structure.
   */
  public static function read(Connection $connection): self {
    $columns = [];

    foreach ($connection->fetchAll("SELECT TABLE_NAME AS table_name, COLUMN_NAME AS name, DATA_TYPE AS type, COLUMN_TYPE AS definition, IS_NULLABLE AS nullable, CHARACTER_MAXIMUM_LENGTH AS max_length, COLLATION_NAME AS collation, COALESCE(GENERATION_EXPRESSION, '') <> '' AS is_generated FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME, ORDINAL_POSITION") as $row) {
      $columns[$row['table_name']][] = new Column((string) $row['name'], strtolower((string) $row['type']), (string) $row['definition'], $row['nullable'] === 'YES', $row['is_generated'] === '1', $row['max_length'] === NULL ? NULL : (int) $row['max_length'], $row['collation']);
    }

    $foreign_keys = self::readForeignKeys($connection);
    $tables = [];
    $views = [];

    foreach ($connection->fetchAll("SELECT TABLE_NAME AS name, TABLE_TYPE AS type FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE IN ('BASE TABLE', 'VIEW') ORDER BY TABLE_NAME") as $row) {
      $name = (string) $row['name'];
      $table_columns = $columns[$name] ?? [];

      // The server lists no columns for a view of something that is missing.
      if ($table_columns === []) {
        throw new ExportException(sprintf('The server shows no columns for "%s". If it is a view, check that everything it uses exists.', $name));
      }

      if ($row['type'] === 'VIEW') {
        $view = self::show($connection, 'VIEW', $name);
        $views[] = new View($name, (string) $view['Create View'], (string) $view['collation_connection'], array_column($table_columns, 'name'));
      }
      else {
        $tables[] = new Table($name, (string) self::show($connection, 'TABLE', $name)['Create Table'], $table_columns, $foreign_keys[$name] ?? []);
      }
    }

    return new self($tables, $views, self::readTriggers($connection));
  }

  /**
   * Read the foreign keys.
   *
   * @return array<array-key, list<\DrevOps\Sanitizer\Database\Dump\ForeignKey>>
   *   The foreign keys, keyed by the name of the table that has them.
   */
  protected static function readForeignKeys(Connection $connection): array {
    $keys = [];

    foreach ($connection->fetchAll('SELECT TABLE_NAME AS table_name, CONSTRAINT_NAME AS name, COLUMN_NAME AS column_name, REFERENCED_TABLE_NAME AS referenced_table, REFERENCED_COLUMN_NAME AS referenced_column FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION') as $row) {
      $keys[$row['table_name']][$row['name']][] = $row;
    }

    return array_map(static fn(array $table_keys): array => array_map(static fn(array $rows): ForeignKey => new ForeignKey((string) $rows[0]['name'], (string) $rows[0]['referenced_table'], array_map(strval(...), array_column($rows, 'referenced_column', 'column_name'))), array_values($table_keys)), $keys);
  }

  /**
   * Read the triggers.
   *
   * @return list<\DrevOps\Sanitizer\Database\Dump\Trigger>
   *   The triggers.
   */
  protected static function readTriggers(Connection $connection): array {
    $triggers = [];

    foreach ($connection->fetchAll('SELECT TRIGGER_NAME AS name, EVENT_OBJECT_TABLE AS table_name FROM INFORMATION_SCHEMA.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() ORDER BY EVENT_OBJECT_TABLE, ACTION_TIMING, EVENT_MANIPULATION, ACTION_ORDER') as $row) {
      $trigger = self::show($connection, 'TRIGGER', (string) $row['name']);
      $triggers[] = new Trigger((string) $row['table_name'], (string) $trigger['SQL Original Statement'], (string) $trigger['sql_mode'], (string) $trigger['collation_connection']);
    }

    return $triggers;
  }

  /**
   * Get the result of a "SHOW CREATE" statement.
   *
   * @return array<string, string|null>
   *   The row of the result.
   */
  protected static function show(Connection $connection, string $type, string $name): array {
    return $connection->fetchAll(sprintf('SHOW CREATE %s %s', $type, Identifier::quote($name)))[0];
  }

}
