<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database;

use AlexSkrypnyk\File\File;
use DrevOps\Sanitizer\Config\ConfigException;
use DrevOps\Sanitizer\Config\PresetLoader;
use DrevOps\Sanitizer\Config\Profile;
use DrevOps\Sanitizer\Database\Dump\Connection;
use DrevOps\Sanitizer\Database\Dump\Dumper;
use DrevOps\Sanitizer\Database\Dump\Plan;
use DrevOps\Sanitizer\Database\Dump\Schema;
use DrevOps\Sanitizer\Database\Rule\PlanBuilder;
use DrevOps\Sanitizer\Database\Rule\RuleParser;
use DrevOps\Sanitizer\Report\Report;

/**
 * Writes a sanitized database dump, or only checks the rules for it.
 *
 * Both build the same plan in the same way, so they refuse the same rules.
 */
class DatabaseExporter {

  /**
   * A table that a database has when a preset is for it, keyed by the preset.
   */
  protected const array PRESET_TABLES = ['drupal' => 'users_field_data'];

  /**
   * Tells how to set the connection.
   */
  protected const string CONNECTION_HELP = 'Set it with the "--host", "--port", "--user" and "--database" options, or the "SANITIZER_DB_HOST", "SANITIZER_DB_PORT", "SANITIZER_DB_USER" and "SANITIZER_DB_DATABASE" variables. Set the password with the "SANITIZER_DB_PASSWORD" variable.';

  /**
   * The warning about a connection that others on the network can read.
   */
  protected const string EXPOSED_WARNING = 'The connection to the database server does not use TLS, and the server is not on this machine. Others on the network between them can read or change the data. To use TLS, set the whole connection with options or variables, and the CA certificate with "--ssl-ca".';

  /**
   * Create an exporter.
   *
   * @param \DrevOps\Sanitizer\Database\DrushConnection $drushConnection
   *   Gives the connection when no part of it is set.
   * @param \Closure(string): void|null $warn
   *   Gets each warning as soon as the connection is open.
   */
  public function __construct(protected DrushConnection $drushConnection = new DrushConnection(), protected ?\Closure $warn = NULL) {}

  /**
   * Write a dump.
   *
   * @param \DrevOps\Sanitizer\Config\Profile $profile
   *   The profile with the rules. Drush is looked for in its directory, and
   *   then in the current directory.
   * @param array<string, mixed> $connection
   *   The connection, keyed by the names that Connection uses. When it is
   *   empty, the connection comes from Drush.
   * @param string $output
   *   Path to the file to write, or "php://stdout". A file is created or
   *   replaced only by a complete dump.
   * @param list<string> $structure_tables
   *   Names or patterns of more tables to write without their rows.
   * @param list<string> $excluded_tables
   *   Names or patterns of more tables to leave out.
   *
   * @return \DrevOps\Sanitizer\Report\Report
   *   What the dump doesn't have, and what the rules did.
   *
   * @throws \DrevOps\Sanitizer\Config\ConfigException
   *   When a rule is wrong, or nothing gives a connection. Nothing is written.
   * @throws \DrevOps\Sanitizer\Database\ExportException
   *   When the connection or the export fails. Standard output can have an
   *   incomplete dump.
   */
  public function export(Profile $profile, #[\SensitiveParameter] array $connection, string $output, array $structure_tables = [], array $excluded_tables = []): Report {
    $source = $this->connect($profile, $connection);
    $plan = $this->createBuilder($profile, $source, $structure_tables, $excluded_tables)->build($source);
    (new Dumper($source))->dump($plan, new DumpTarget($output));

    return $this->createReport($plan);
  }

  /**
   * Check the rules in the same way as an export, without reading any row.
   *
   * @param \DrevOps\Sanitizer\Config\Profile $profile
   *   The profile with the rules.
   * @param array<string, mixed> $connection
   *   The connection, keyed by the names that Connection uses.
   * @param list<string> $structure_tables
   *   Names or patterns of more tables to write without their rows.
   * @param list<string> $excluded_tables
   *   Names or patterns of more tables to leave out.
   *
   * @return \DrevOps\Sanitizer\Report\Report
   *   The entries that match no table, and the foreign keys to missing rows.
   *
   * @throws \DrevOps\Sanitizer\Config\ConfigException
   *   When a rule is wrong, or nothing gives a connection.
   * @throws \DrevOps\Sanitizer\Database\ExportException
   *   When the connection fails.
   */
  public function check(Profile $profile, #[\SensitiveParameter] array $connection, array $structure_tables = [], array $excluded_tables = []): Report {
    $source = $this->connect($profile, $connection);
    $builder = $this->createBuilder($profile, $source, $structure_tables, $excluded_tables);
    $plan = $builder->build($source);

    return (new Report())
      ->addNames('Rules that match no table', array_fill_keys($builder->getUnmatchedPatterns(), []))
      ->addNames('Tables with foreign keys to rows that are left out', $plan->getIncompleteForeignKeys());
  }

  /**
   * Connect to the source database.
   *
   * Values from different sources are never mixed: the password of the site
   * could go to another server.
   *
   * @param \DrevOps\Sanitizer\Config\Profile $profile
   *   The profile.
   * @param array<string, mixed> $connection
   *   The connection, or an empty list to ask Drush for it.
   */
  protected function connect(Profile $profile, #[\SensitiveParameter] array $connection): Connection {
    if ($connection === []) {
      $connection = $this->drushConnection->find([$profile->directory, File::cwd()]) ?? throw new ConfigException(sprintf('No database connection is set, and Drush is not in "%s/vendor/bin" or in the same place in the current directory. %s', $profile->directory, static::CONNECTION_HELP));
    }
    elseif (!isset($connection['name'])) {
      throw new ConfigException('The database connection has no database name. ' . static::CONNECTION_HELP);
    }

    $source = new Connection($connection);

    if ($this->warn instanceof \Closure && Connection::isExposed($connection)) {
      ($this->warn)(static::EXPOSED_WARNING);
    }

    return $source;
  }

  /**
   * Create the builder of the plan.
   *
   * @param \DrevOps\Sanitizer\Config\Profile $profile
   *   The profile.
   * @param \DrevOps\Sanitizer\Database\Dump\Connection $source
   *   The connection to the source database.
   * @param list<string> $structure_tables
   *   Names or patterns of more tables to write without their rows.
   * @param list<string> $excluded_tables
   *   Names or patterns of more tables to leave out.
   */
  protected function createBuilder(Profile $profile, Connection $source, array $structure_tables, array $excluded_tables): PlanBuilder {
    $schema = Schema::read($source);
    $preset = [];

    if ($profile->preset !== NULL) {
      $table = static::PRESET_TABLES[$profile->preset];

      if (!in_array($table, array_column($schema->tables, 'name'), TRUE)) {
        throw new ConfigException(sprintf('The database has no "%s" table, so the preset "%s" does not match it. Remove the preset from the profile, and write the rules for the tables of this database.', $table, $profile->preset));
      }

      $preset = (new RuleParser())->parse((array) PresetLoader::load($profile->preset)['tables'], 'tables');
    }

    return new PlanBuilder($schema, $profile->getTables(), $preset, $structure_tables, $excluded_tables);
  }

  /**
   * Create the report of a complete dump.
   */
  protected function createReport(Plan $plan): Report {
    $without_rows = [];
    $with_rules = [];
    $emptied = [];
    $missing = [];

    foreach ($plan->getTables() as $table) {
      if (!$plan->hasRows($table)) {
        $without_rows[$table->name] = [];

        continue;
      }

      foreach ($plan->getReplacers($table) as $replacer) {
        $with_rules[$table->name][] = $replacer->column->name;
        $name = $table->name . '.' . $replacer->column->name;

        foreach ($replacer->getStructuredData() as $structured_data) {
          $emptied[$name] = ($emptied[$name] ?? 0) + $structured_data->getEmptiedCount();
          $missing[$name] = [...$missing[$name] ?? [], ...$structured_data->getMissingPaths()];
        }
      }
    }

    $report = (new Report())->addNames('Tables without data', $without_rows)->addNames('Tables with rules', $with_rules);

    if ($emptied === []) {
      return $report;
    }

    return $report
      ->addNames('Columns with values that could not be read and were emptied', array_map(static fn(int $count): array => [(string) $count], array_filter($emptied)))
      ->addNames('Columns with paths that no row had', array_filter($missing));
  }

}
