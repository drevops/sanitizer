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
   */
  public function __construct(protected Schema $schema, protected array $modes = []) {
    $names = array_column([...$schema->tables, ...$schema->views], 'name');
    $unknown = array_diff(array_map(strval(...), array_keys($modes)), $names);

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
