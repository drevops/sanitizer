<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Dump;

/**
 * Says what a dump has of each table, before any row is read.
 */
readonly class Plan {

  /**
   * Create a plan.
   *
   * @param \DrevOps\Sanitizer\Database\Dump\Schema $schema
   *   The structure of the source database.
   * @param array<array-key, \DrevOps\Sanitizer\Database\Dump\TableMode> $modes
   *   What to do with the tables and views, keyed by their exact names. The
   *   ones that are not in it are copied. A view has no rows, so it is either
   *   copied or excluded.
   * @param array<array-key, string> $conditions
   *   The SQL conditions for the rows, keyed by table.
   * @param array<array-key, array<int, \DrevOps\Sanitizer\Database\Rule\ColumnReplacer>> $replacers
   *   The replacers of the values, keyed by table and by the index of the
   *   column in a row.
   */
  public function __construct(protected Schema $schema, protected array $modes = [], protected array $conditions = [], protected array $replacers = []) {
    $names = array_column([...$schema->tables, ...$schema->views], 'name');
    $unknown = array_diff(array_map(strval(...), array_keys($modes + $conditions + $replacers)), $names);

    if ($unknown !== []) {
      throw new \InvalidArgumentException(sprintf('The database has no table or view "%s".', implode('", "', $unknown)));
    }
  }

  /**
   * Get the tables that are in the dump.
   *
   * @return list<\DrevOps\Sanitizer\Database\Dump\Table>
   *   The tables.
   */
  public function getTables(): array {
    return array_values(array_filter($this->schema->tables, fn(Table $table): bool => $this->getMode($table->name) !== TableMode::Exclude));
  }

  /**
   * Check if the dump has the rows of a table.
   */
  public function hasRows(Table $table): bool {
    return $this->getMode($table->name) === TableMode::Copy;
  }

  /**
   * Get the SQL condition for the rows of a table.
   *
   * @return string|null
   *   The condition, or NULL when the dump has all rows.
   */
  public function getCondition(Table $table): ?string {
    return $this->conditions[$table->name] ?? NULL;
  }

  /**
   * Get the replacers of the values of a table.
   *
   * @return array<int, \DrevOps\Sanitizer\Database\Rule\ColumnReplacer>
   *   The replacers, keyed by the index of the column in a row.
   */
  public function getReplacers(Table $table): array {
    return $this->replacers[$table->name] ?? [];
  }

  /**
   * Get the foreign keys that can point to rows that the dump doesn't have.
   *
   * @return array<array-key, list<string>>
   *   The names of the referenced tables, keyed by the table with the keys.
   */
  public function getIncompleteForeignKeys(): array {
    $names = [];

    foreach ($this->schema->tables as $table) {
      if (!$this->hasRows($table)) {
        continue;
      }

      foreach ($table->foreignKeys as $foreign_key) {
        if ($this->getMode($foreign_key->referencedTable) !== TableMode::Copy || isset($this->conditions[$foreign_key->referencedTable])) {
          $names[$table->name][] = $foreign_key->referencedTable;
        }
      }
    }

    return array_map(static fn(array $tables): array => array_values(array_unique($tables)), $names);
  }

  /**
   * Get the views that are in the dump.
   *
   * @return list<\DrevOps\Sanitizer\Database\Dump\View>
   *   The views.
   */
  public function getViews(): array {
    return array_values(array_filter($this->schema->views, fn(View $view): bool => $this->getMode($view->name) !== TableMode::Exclude));
  }

  /**
   * Get the triggers of the tables that are in the dump.
   *
   * @return list<\DrevOps\Sanitizer\Database\Dump\Trigger>
   *   The triggers.
   */
  public function getTriggers(): array {
    return array_values(array_filter($this->schema->triggers, fn(Trigger $trigger): bool => $this->getMode($trigger->table) !== TableMode::Exclude));
  }

  /**
   * Get the mode of a table or view.
   */
  protected function getMode(string $name): TableMode {
    return $this->modes[$name] ?? TableMode::Copy;
  }

}
