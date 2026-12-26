<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Rule;

use DrevOps\Sanitizer\Config\ConfigException;
use DrevOps\Sanitizer\Database\Dump\Connection;
use DrevOps\Sanitizer\Database\Dump\Plan;
use DrevOps\Sanitizer\Database\Dump\RowReader;
use DrevOps\Sanitizer\Database\Dump\Schema;
use DrevOps\Sanitizer\Database\Dump\Table;
use DrevOps\Sanitizer\Database\Dump\TableMode;

/**
 * Turns the rules of a run into the plan of a dump.
 *
 * Checks all rules against the structure of the database, and reads no rows.
 */
class PlanBuilder {

  /**
   * Create a builder.
   *
   * @param \DrevOps\Sanitizer\Database\Dump\Schema $schema
   *   The structure of the source database.
   * @param list<\DrevOps\Sanitizer\Database\Rule\TableEntry> $profile
   *   The entries of the profile.
   * @param list<\DrevOps\Sanitizer\Database\Rule\TableEntry> $preset
   *   The entries of the preset. The ones of the profile win over them.
   * @param list<string> $structureTables
   *   Names or patterns of more tables to write without their rows.
   * @param list<string> $excludedTables
   *   Names or patterns of more tables to leave out.
   */
  public function __construct(
    protected Schema $schema,
    protected array $profile,
    protected array $preset = [],
    protected array $structureTables = [],
    protected array $excludedTables = [],
  ) {}

  /**
   * Build the plan.
   *
   * @param \DrevOps\Sanitizer\Database\Dump\Connection $connection
   *   The connection to the source database, which checks the SQL in the rules.
   *
   * @throws \DrevOps\Sanitizer\Config\ConfigException
   *   When a rule can't be used with the database.
   * @throws \DrevOps\Sanitizer\Database\ExportException
   *   When the connection fails.
   */
  public function build(Connection $connection): Plan {
    $this->checkColumns();
    $this->checkViews();
    $modes = [];
    $conditions = [];
    $replacers = [];

    foreach ($this->schema->tables as $table) {
      $modes[$table->name] = $this->getMode($table->name);
      $where = $this->resolve($table->name, '"where" conditions', static fn(TableEntry $entry): ?string => $entry->where);

      if ($where !== NULL) {
        $this->checkCondition($connection, $table, $where);
        $conditions[$table->name] = $where;
      }

      $table_replacers = (new ReplacementFactory($table, $this->getColumnRules($table)))->create();

      if ($table_replacers !== []) {
        $replacers[$table->name] = $table_replacers;
      }
    }

    foreach ($this->schema->views as $view) {
      $mode = $this->getMode($view->name);
      $modes[$view->name] = $mode === TableMode::Exclude ? $mode : TableMode::Copy;
    }

    return new Plan($this->schema, $modes, $conditions, $replacers);
  }

  /**
   * Find the names and patterns that match no table or view.
   *
   * @return list<string>
   *   The names and patterns. The ones of an option start with its name.
   */
  public function getUnmatchedPatterns(): array {
    $patterns = [];

    foreach ([...$this->preset, ...$this->profile] as $entry) {
      $patterns[$entry->pattern] = $entry;
    }

    foreach (['--structure-tables' => $this->structureTables, '--exclude-tables' => $this->excludedTables] as $option => $names) {
      foreach ($names as $name) {
        $patterns[$option . ': ' . $name] = new TableEntry($name);
      }
    }

    $names = array_column([...$this->schema->tables, ...$this->schema->views], 'name');
    $unmatched = array_filter($patterns, static fn(TableEntry $entry): bool => !array_any($names, $entry->matches(...)));

    return array_map(strval(...), array_keys($unmatched));
  }

  /**
   * Check that every column with a rule exists.
   */
  protected function checkColumns(): void {
    $errors = [];

    foreach ([...$this->profile, ...$this->preset] as $entry) {
      $tables = array_filter($this->schema->tables, static fn(Table $table): bool => $entry->matches($table->name));

      if ($tables === []) {
        continue;
      }

      foreach (array_map(strval(...), array_keys($entry->columns)) as $column) {
        if (!array_any($tables, static fn(Table $table): bool => $table->hasColumn($column))) {
          $errors[] = $entry->isPattern() ? sprintf('No table that "%s" matches has the column "%s".', $entry->pattern, $column) : sprintf('The table "%s" has no column "%s".', $entry->pattern, $column);
        }
      }
    }

    if ($errors !== []) {
      throw new ConfigException(implode("\n", $errors));
    }
  }

  /**
   * Check that a view has no rules for rows, because the dump has none.
   */
  protected function checkViews(): void {
    $views = array_column($this->schema->views, 'name');

    foreach ([...$this->profile, ...$this->preset] as $entry) {
      if (in_array($entry->pattern, $views, TRUE) && ($entry->mode === TableMode::Structure || $entry->where !== NULL || $entry->columns !== [])) {
        throw new ConfigException(sprintf('"%s" is a view, so it can only have the mode "keep" or "exclude". Write the other rules for its tables.', $entry->pattern));
      }
    }
  }

  /**
   * Get what the dump has of a table or view.
   */
  protected function getMode(string $table): TableMode {
    $mode = $this->resolve($table, 'modes', static fn(TableEntry $entry): ?TableMode => $entry->mode) ?? TableMode::Copy;

    // The options can only leave more out.
    return match (TRUE) {
      $mode === TableMode::Exclude, $this->matchesAny($this->excludedTables, $table) => TableMode::Exclude,
      $this->matchesAny($this->structureTables, $table) => TableMode::Structure,
      default => $mode,
    };
  }

  /**
   * Get the rules of a table that change a value.
   *
   * @return array<array-key, list<\DrevOps\Sanitizer\Database\Rule\Rule>>
   *   The rules, keyed by column.
   */
  protected function getColumnRules(Table $table): array {
    $columns = [];

    foreach ([...$this->profile, ...$this->preset] as $entry) {
      if ($entry->matches($table->name)) {
        $columns += $entry->columns;
      }
    }

    $rules = [];

    foreach (array_map(strval(...), array_keys($columns)) as $column) {
      // A pattern can match tables that don't have all of its columns.
      if (!$table->hasColumn($column)) {
        continue;
      }

      $column_rules = $this->resolve($table->name, sprintf('rules for the column "%s"', $column), static fn(TableEntry $entry): ?array => $entry->columns[$column] ?? NULL) ?? [];

      if (array_any($column_rules, static fn(Rule $rule): bool => $rule->name !== ReplacementName::Keep)) {
        $rules[$column] = $column_rules;
      }
    }

    return $rules;
  }

  /**
   * Find the setting that wins for a table.
   *
   * The profile wins over the preset. In each of them, the exact name wins over
   * a pattern.
   *
   * @param string $table
   *   The name of the table.
   * @param string $subject
   *   What the settings are, for the message.
   * @param \Closure(\DrevOps\Sanitizer\Database\Rule\TableEntry): (T|null) $get
   *   Gets the setting of an entry, or NULL when the entry doesn't have it.
   *
   * @return T|null
   *   The setting, or NULL when no entry has it.
   *
   * @template T
   */
  protected function resolve(string $table, string $subject, \Closure $get): mixed {
    foreach ([$this->profile, $this->preset] as $entries) {
      $found = [];

      foreach ($entries as $entry) {
        $value = $entry->matches($table) ? $get($entry) : NULL;

        if ($value === NULL) {
          continue;
        }

        if (!$entry->isPattern()) {
          return $value;
        }

        $found[$entry->pattern] = $value;
      }

      $first = array_key_first($found);

      foreach ($found as $pattern => $value) {
        if (serialize($value) !== serialize($found[$first])) {
          throw new ConfigException(sprintf('The patterns "%s" and "%s" have different %s of "%s". Add an entry with the exact name of the table.', $first, $pattern, $subject, $table));
        }
      }

      if ($first !== NULL) {
        return $found[$first];
      }
    }

    return NULL;
  }

  /**
   * Check the SQL condition of a table, without running it.
   */
  protected function checkCondition(Connection $connection, Table $table, string $where): void {
    $error = $connection->findError(RowReader::createQuery($table, $where));

    if ($error !== NULL) {
      throw new ConfigException(sprintf('"where" of the table "%s" is not valid: %s', $table->name, $error));
    }
  }

  /**
   * Check if a table matches 1 of the names or patterns.
   *
   * @param list<string> $patterns
   *   The names or patterns.
   * @param string $table
   *   The name of the table.
   */
  protected function matchesAny(array $patterns, string $table): bool {
    return array_any($patterns, static fn(string $pattern): bool => (new TableEntry($pattern))->matches($table));
  }

}
