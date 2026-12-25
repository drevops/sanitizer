<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DatabaseException;
use DrevOps\Sanitizer\Config\ConfigException;
use Smile\GdprDump\Config\Config;
use Smile\GdprDump\Converter\ConditionBuilder;
use Smile\GdprDump\Database\DatabaseFactory;
use Smile\GdprDump\Database\Metadata\MetadataInterface;
use Smile\GdprDump\Dumper\Config\Definition\TableConfig;
use Smile\GdprDump\Dumper\Config\Validation\QueryValidator;
use Smile\GdprDump\Dumper\DumperInterface;

/**
 * Checks a gdpr-dump configuration against the database.
 *
 * Reads only the names and types of tables and columns, never their content.
 */
class RuleChecker {

  /**
   * Column types that the "hex_blob" setting applies to.
   */
  protected const array BINARY_TYPES = [
    'binary',
    'bit',
    'blob',
    'geometry',
    'geometrycollection',
    'linestring',
    'longblob',
    'mediumblob',
    'multilinestring',
    'multipoint',
    'multipolygon',
    'point',
    'polygon',
    'tinyblob',
    'varbinary',
    'vector',
  ];

  /**
   * The table that every database of a preset's kind has, keyed by preset.
   */
  protected const array PRESET_TABLES = ['drupal' => 'users_field_data'];

  /**
   * Check the configuration.
   *
   * @param \Smile\GdprDump\Dumper\DumperInterface $dumper
   *   The gdpr-dump dumper.
   * @param \Smile\GdprDump\Config\Config $config
   *   A configuration that matches the schema and has a connection. It stays
   *   unchanged.
   * @param string|null $preset
   *   The name of the preset that is in the configuration.
   *
   * @return list<string>
   *   The table names and patterns that match no table, such as
   *   "tables: cache_*".
   *
   * @throws \DrevOps\Sanitizer\Config\ConfigException
   *   When a rule can't be used with the database.
   * @throws \DrevOps\Sanitizer\Database\ExportException
   *   When the connection fails.
   */
  public function check(DumperInterface $dumper, Config $config, ?string $preset): array {
    try {
      $database = (new DatabaseFactory())->create($config);
      $metadata = $database->getMetadata();
      $connection = $database->getConnection();
      $this->checkPresetTable($metadata->getTableNames(), $preset);
      $unmatched = $this->findUnmatchedTables($config, $metadata->getTableNames());
      $this->checkColumns($config, $metadata);

      // The dumper replaces the table patterns with the names of the tables,
      // and runs the queries of the variables even in a dry run.
      $resolved_config = clone $config;
      $resolved_config->set('variables', []);
      $dumper->dump($resolved_config, TRUE);

      $this->checkOverlappingPatterns($config, $resolved_config);
      $this->checkBinaryColumns($resolved_config, $connection);
      $this->checkConditions($resolved_config);
      $this->checkQueries($config, $resolved_config, $connection);
      $connection->close();
    }
    catch (DatabaseException | \PDOException | \ErrorException $exception) {
      throw new ExportException($exception->getMessage(), 0, $exception);
    }
    catch (ConfigException | ExportException $exception) {
      throw $exception;
    }
    catch (\Throwable $exception) {
      throw new ConfigException($exception->getMessage(), 0, $exception);
    }

    return $unmatched;
  }

  /**
   * Check that the database is of the kind that the preset is for.
   *
   * Rules for missing tables are ignored, so with other table names the dump
   * would have the real data.
   *
   * @param array<string> $tables
   *   The names of the tables in the database.
   * @param string|null $preset
   *   The name of the preset.
   */
  protected function checkPresetTable(array $tables, ?string $preset): void {
    if ($preset === NULL) {
      return;
    }

    $table = static::PRESET_TABLES[$preset];

    if (!in_array($table, $tables, TRUE)) {
      throw new ConfigException(sprintf('The database has no "%s" table, so the preset "%s" does not match it. Remove the preset from the profile, and write the rules for the tables of this database.', $table, $preset));
    }
  }

  /**
   * Find the table names and patterns that match no table.
   *
   * @param \Smile\GdprDump\Config\Config $config
   *   The configuration.
   * @param array<string> $tables
   *   The names of the tables in the database.
   *
   * @return list<string>
   *   The names and patterns, each after its section of the configuration.
   */
  protected function findUnmatchedTables(Config $config, array $tables): array {
    $patterns = [
      'tables' => array_keys((array) $config->get('tables')),
      'tables_whitelist' => (array) $config->get('tables_whitelist'),
      'tables_blacklist' => (array) $config->get('tables_blacklist'),
    ];
    $unmatched = [];

    foreach ($patterns as $section => $names) {
      /** @var string|int $name */
      foreach ($names as $name) {
        if (!array_any($tables, fn(string $table): bool => $this->matches($name, $table))) {
          $unmatched[] = $section . ': ' . $name;
        }
      }
    }

    return $unmatched;
  }

  /**
   * Check that every column with a converter exists.
   *
   * The dumper reports only the first missing column.
   */
  protected function checkColumns(Config $config, MetadataInterface $metadata): void {
    /** @var array<string, array{converters?: array<string, array<string, mixed>>}> $rules */
    $rules = (array) $config->get('tables');
    $errors = [];

    foreach ($rules as $pattern => $rule) {
      $converters = $this->getEnabledConverters($rule);

      foreach ($converters === [] ? [] : $metadata->getTableNames() as $table) {
        if (!$this->matches($pattern, $table)) {
          continue;
        }

        foreach (array_diff(array_map(strval(...), array_keys($converters)), $metadata->getColumnNames($table)) as $column) {
          $errors[] = sprintf('The table "%s" uses a converter on an undefined column "%s".', $table, $column);
        }
      }
    }

    if ($errors !== []) {
      throw new ConfigException(implode("\n", array_unique($errors)));
    }
  }

  /**
   * Check that every rule for a column is used.
   *
   * When several patterns match a table, gdpr-dump uses only the converters of
   * the first one. The columns of the others would keep their real values. A
   * table without data has no values to keep.
   */
  protected function checkOverlappingPatterns(Config $config, Config $resolved_config): void {
    /** @var array<string, array{converters?: array<string, array<string, mixed>>}> $rules */
    $rules = (array) $config->get('tables');
    /** @var array<string, array{converters?: array<string, array<string, mixed>>, truncate?: bool}> $tables */
    $tables = (array) $resolved_config->get('tables');

    foreach ($rules as $pattern => $rule) {
      $converters = $this->getEnabledConverters($rule);

      foreach ($tables as $table => $resolved_rule) {
        if ($resolved_rule['truncate'] ?? FALSE) {
          continue;
        }

        $unused = array_diff_key($converters, $this->getEnabledConverters($resolved_rule));

        if ($unused !== [] && $this->matches($pattern, $table)) {
          throw new ConfigException(sprintf('The rule for the column "%s.%s" under "%s" is not used, because an earlier table pattern matches the same table. Put all converters of the table under 1 name.', $table, array_key_first($unused), $pattern));
        }
      }
    }
  }

  /**
   * Check that no rule gets the hexadecimal form of a binary value.
   *
   * With "hex_blob", a converter gets hexadecimal text and its result is
   * written as hexadecimal. Converters of structured data find nothing to
   * replace in it and return the real value, and others make the dump invalid.
   */
  protected function checkBinaryColumns(Config $config, Connection $connection): void {
    $settings = (array) $config->get('dump');

    if ($settings['hex_blob'] !== TRUE) {
      return;
    }

    $columns = $connection->fetchAllNumeric('SELECT TABLE_NAME, COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND DATA_TYPE IN (?) ORDER BY TABLE_NAME, ORDINAL_POSITION', [static::BINARY_TYPES], [ArrayParameterType::STRING]);

    /** @var array<string, array{converters?: array<string, array{converter?: string, disabled?: bool}>}> $tables */
    $tables = (array) $config->get('tables');

    /** @var array{string, string} $names */
    foreach ($columns as $names) {
      [$table, $column] = $names;
      $rule = $tables[$table]['converters'][$column] ?? ['disabled' => TRUE];

      if (($rule['disabled'] ?? FALSE) || ($rule['converter'] ?? '') === 'setNull') {
        continue;
      }

      throw new ConfigException(sprintf('The rule for the binary column "%s.%s" cannot be used while "dump.hex_blob" is on. Use the "setNull" converter, or set "hex_blob: false" in the "dump" section.', $table, $column));
    }
  }

  /**
   * Check the PHP syntax of the conditions, without running them.
   *
   * The dumper parses a condition only when it gets the first row.
   */
  protected function checkConditions(Config $config): void {
    /** @var array<string, array{converters?: array<string, array<string, mixed>>, skip_conversion_if?: string}> $tables */
    $tables = (array) $config->get('tables');

    foreach ($tables as $table => $rule) {
      $conditions = [$rule['skip_conversion_if'] ?? ''];
      $converters = $this->getEnabledConverters($rule);
      array_walk_recursive($converters, static function (mixed $value, string|int $key) use (&$conditions): void {
        if ($key === 'condition' && is_string($value)) {
          $conditions[] = $value;
        }
      });

      foreach (array_filter($conditions, static fn(string $condition): bool => $condition !== '') as $condition) {
        try {
          token_get_all('<?php ' . (new ConditionBuilder())->build($condition), TOKEN_PARSE);
        }
        catch (\ParseError $error) {
          throw new ConfigException(sprintf('The condition "%s" of the table "%s" is not valid: %s.', $condition, $table, $error->getMessage()), 0, $error);
        }
      }
    }
  }

  /**
   * Check the SQL in the rules, without running it.
   *
   * @param \Smile\GdprDump\Config\Config $config
   *   The configuration.
   * @param \Smile\GdprDump\Config\Config $resolved_config
   *   The configuration with the names of the tables in place of the patterns.
   * @param \Doctrine\DBAL\Connection $connection
   *   The connection to the database.
   */
  protected function checkQueries(Config $config, Config $resolved_config, Connection $connection): void {
    /** @var \PDO $pdo */
    $pdo = $connection->getNativeConnection();
    // The server parses a native prepared statement and finds its tables and
    // columns. An emulated one doesn't reach the server until it runs.
    $pdo->setAttribute(\PDO::ATTR_EMULATE_PREPARES, FALSE);

    $validator = new QueryValidator(['select']);

    /** @var string $query */
    foreach ((array) $config->get('variables') as $name => $query) {
      $validator->validate($query);
      $this->prepare($pdo, $query, sprintf('The query of the variable "%s"', $name));
    }

    /** @var array{init_commands: list<string>} $settings */
    $settings = (array) $config->get('dump');

    foreach ($settings['init_commands'] as $command) {
      $this->prepare($pdo, $command, sprintf('The command "%s" in "dump.init_commands"', $command));
    }

    // The dump reads the tables in this mode, and it decides what quotes mean.
    $pdo->exec(DatabaseExporter::SQL_MODE_COMMAND);

    /** @var array<string, array<string, mixed>> $tables */
    $tables = (array) $resolved_config->get('tables');

    foreach ($tables as $table => $rule) {
      $table_config = new TableConfig((string) $table, $rule);
      $select = 'SELECT 1 FROM ' . $connection->quoteIdentifier((string) $table);

      if ($table_config->hasWhereCondition()) {
        $this->prepare($pdo, sprintf('%s WHERE (%s)', $select, $table_config->getWhereCondition()), sprintf('"where" of the table "%s"', $table));
      }

      foreach ($table_config->getSortOrders() as $sort_order) {
        $this->prepare($pdo, sprintf('%s ORDER BY %s', $select, $connection->quoteIdentifier($sort_order->getColumn())), sprintf('"order_by" of the table "%s"', $table));
      }
    }
  }

  /**
   * Prepare a statement on the server, without running it.
   *
   * @param \PDO $pdo
   *   The connection, with emulated prepared statements off.
   * @param string $sql
   *   The statement.
   * @param string $subject
   *   What the statement is, for the error message.
   */
  protected function prepare(\PDO $pdo, string $sql, string $subject): void {
    try {
      $pdo->prepare($sql);
    }
    catch (\PDOException $exception) {
      $code = $exception->errorInfo[1] ?? 0;

      // The client library has the codes from 2000 to 2999, such as a lost
      // connection. The others come from the server.
      if ($code >= 2000 && $code < 3000) {
        throw $exception;
      }

      throw new ConfigException(sprintf('%s is not valid: %s', $subject, $exception->getMessage()), 0, $exception);
    }
  }

  /**
   * Get the converters of a table that aren't disabled.
   *
   * @param array{converters?: array<string, array<string, mixed>>} $rule
   *   The rule for the table.
   *
   * @return array<string, array<string, mixed>>
   *   The converters, keyed by column.
   */
  protected function getEnabledConverters(array $rule): array {
    return array_filter($rule['converters'] ?? [], static fn(array $converter): bool => !($converter['disabled'] ?? FALSE));
  }

  /**
   * Tell whether a table matches a pattern, in the same way as gdpr-dump.
   */
  protected function matches(string|int $pattern, string|int $table): bool {
    // phpcs:ignore Drupal.Functions.DiscouragedFunctions.Discouraged
    return fnmatch((string) $pattern, (string) $table);
  }

}
