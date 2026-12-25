<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database;

use AlexSkrypnyk\File\File;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Exception as DatabaseException;
use DrevOps\Sanitizer\Config\ConfigException;
use DrevOps\Sanitizer\Report\Report;
use Druidfi\Mysqldump\Mysqldump;
use Smile\GdprDump\AppKernel;
use Smile\GdprDump\Config\Config;
use Smile\GdprDump\Config\Loader\ConfigLoader;
use Smile\GdprDump\Config\Validator\JsonSchemaValidator;
use Smile\GdprDump\Database\DatabaseFactory;
use Smile\GdprDump\Database\DatabaseInterface;
use Smile\GdprDump\Dumper\Config\DumperConfig;
use Smile\GdprDump\Dumper\DumperInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Yaml\Yaml;

/**
 * Writes a sanitized database dump with gdpr-dump, in the same process.
 */
class DatabaseExporter {

  /**
   * Values of the "dump" settings that the configuration doesn't set.
   */
  protected const array DUMP_SETTINGS = [
    // An "INSERT" without column names doesn't load into a table that has an
    // invisible column.
    'complete_insert' => TRUE,
    'default_character_set' => 'utf8mb4',
    'hex_blob' => TRUE,
    'single_transaction' => TRUE,
    'skip_definer' => TRUE,
  ];

  /**
   * Sets the SQL mode that the dump sets when it is loaded.
   *
   * The mode decides how values and names are quoted. With another one, a value
   * can end its quotes early and run as SQL when the dump is loaded.
   */
  protected const string SQL_MODE_COMMAND = "SET SESSION sql_mode='NO_AUTO_VALUE_ON_ZERO'";

  /**
   * Tells how to set the connection.
   */
  protected const string CONNECTION_HELP = 'Set it with the "--host", "--port", "--user" and "--database" options, or the "SANITIZER_DB_HOST", "SANITIZER_DB_PORT", "SANITIZER_DB_USER" and "SANITIZER_DB_DATABASE" variables. Set the password with the "SANITIZER_DB_PASSWORD" variable.';

  /**
   * Keys of the "database" section that say where and how to connect.
   */
  protected const array CONNECTION_KEYS = ['host', 'name', 'password', 'port', 'unix_socket', 'user'];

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

  public function __construct(protected DrushConnection $drushConnection = new DrushConnection()) {}

  /**
   * Write a dump.
   *
   * @param array<mixed> $rules
   *   The gdpr-dump configuration.
   * @param string $directory
   *   Absolute path to the directory where relative paths in "extends" start.
   *   Drush is looked for in it, and then in the current directory.
   * @param array<string, string> $connection
   *   Values that replace the ones in the "database" section of the rules.
   * @param string $output
   *   Path to the file to write, or "php://stdout". Replaces "dump.output" in
   *   the rules. A file is created or replaced only by a complete dump.
   * @param string|null $preset
   *   The name of the preset that the rules are merged into.
   * @param list<string> $structure_tables
   *   Names or patterns of tables to write without their data, in addition to
   *   the ones in the rules.
   * @param list<string> $excluded_tables
   *   Names or patterns of tables to leave out, in addition to the ones in the
   *   rules.
   *
   * @return \DrevOps\Sanitizer\Report\Report
   *   The tables without data, and the tables and columns with rules.
   *
   * @throws \DrevOps\Sanitizer\Config\ConfigException
   *   When gdpr-dump refuses the configuration, or nothing gives a connection.
   *   Nothing is written.
   * @throws \DrevOps\Sanitizer\Database\ExportException
   *   When the connection or the export fails. Standard output can have an
   *   incomplete dump.
   */
  public function export(array $rules, string $directory, array $connection, string $output, ?string $preset = NULL, array $structure_tables = [], array $excluded_tables = []): Report {
    $kernel = new AppKernel();
    // Sets an error handler that turns PHP warnings into exceptions, so a
    // failed write stops the export.
    $kernel->boot();

    try {
      $container = $kernel->getContainer();
      $config = $this->createConfig($container, $rules, $directory, $connection, $preset, $structure_tables, $excluded_tables);

      // This sets the adapter for all instances. gdpr-dump creates its own one.
      (new Mysqldump('mysql:host=localhost;dbname=any'))->addTypeAdapter(TypeAdapter::class);

      /** @var \Smile\GdprDump\Dumper\DumperInterface $dumper */
      $dumper = $container->get('dumper');
      $this->check($dumper, $config, $preset);
      $this->dump($dumper, $config, new DumpTarget($output));

      return $this->createReport($config);
    }
    finally {
      restore_error_handler();
    }
  }

  /**
   * Create a complete and valid gdpr-dump configuration.
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The gdpr-dump services.
   * @param array<mixed> $rules
   *   The gdpr-dump configuration.
   * @param string $directory
   *   Absolute path to the directory where relative paths in "extends" start.
   * @param array<string, string> $connection
   *   Values that replace the ones in the "database" section of the rules.
   * @param string|null $preset
   *   The name of the preset that the rules are merged into.
   * @param list<string> $structure_tables
   *   Names or patterns of tables to write without their data.
   * @param list<string> $excluded_tables
   *   Names or patterns of tables to leave out.
   */
  protected function createConfig(ContainerInterface $container, array $rules, string $directory, array $connection, ?string $preset, array $structure_tables, array $excluded_tables): Config {
    $preset_rules = $preset === NULL ? [] : $this->loadPreset($preset);
    $config = new Config($preset_rules);

    try {
      $this->loadParents($container, $config, $rules['extends'] ?? [], $directory);
      unset($rules['extends']);
      $config->merge($rules);

      $this->checkPresetRules($preset_rules, $config->toArray());

      // The schema refuses an empty section with a message about its type. With
      // a driver in it, the check of the connection finds what is missing.
      $this->overrideSection($config, 'database', static fn(array $section): array => $connection + $section ?: ['driver' => DatabaseInterface::DRIVER_MYSQL]);
      $this->overrideSection($config, 'dump', static function (array $section): array {
        unset($section['output']);
        $commands = $section['init_commands'] ?? [];

        if (is_array($commands)) {
          $section['init_commands'] = [...array_values($commands), static::SQL_MODE_COMMAND];
        }

        return $section + static::DUMP_SETTINGS;
      });

      try {
        /** @var \Smile\GdprDump\Config\Compiler\CompilerInterface $compiler */
        $compiler = $container->get('config.compiler');
        $compiler->compile($config);
      }
      catch (\Throwable $exception) {
        // The compiler doesn't expect a section of a wrong type. The schema has
        // a message for it.
        if ($exception instanceof \TypeError) {
          $this->validate($config);
        }

        throw $exception;
      }

      // The compiler merges the "if_version" rules, which could replace these.
      $this->addStructureTables($config, $structure_tables);
      $this->overrideSection($config, 'tables_blacklist', static fn(array $section): array => array_merge(array_values($section), $excluded_tables));

      $this->validate($config);
      $this->completeConnection($config, $directory);
    }
    catch (ConfigException | ExportException $exception) {
      throw $exception;
    }
    catch (\Throwable $exception) {
      throw new ConfigException($this->hideDatabaseUrl($exception->getMessage(), $config), 0, $exception);
    }

    return $config;
  }

  /**
   * Add tables that are written without their data to the rules.
   *
   * @param \Smile\GdprDump\Config\Config $config
   *   The configuration.
   * @param list<string> $patterns
   *   Names or patterns of the tables.
   */
  protected function addStructureTables(Config $config, array $patterns): void {
    $this->overrideSection($config, 'tables', static function (array $section) use ($patterns): array {
      $rules = [];

      foreach ($patterns as $pattern) {
        $rule = $section[$pattern] ?? [];
        // A rule that isn't a map stays unchanged, for the schema to refuse.
        $rules[$pattern] = is_array($rule) ? ['truncate' => TRUE] + $rule : $rule;
      }

      // For each setting of a table, gdpr-dump uses the first pattern that has
      // it. After a pattern with "truncate: false", these would have no effect.
      return $rules + $section;
    });
  }

  /**
   * Get the connection from Drush when nothing else sets a part of it.
   *
   * Values from different sources are never mixed: the password of the site
   * could go to another server.
   */
  protected function completeConnection(Config $config, string $directory): void {
    /** @var array<string, mixed> $section */
    $section = $config->get('database');
    $is_set = array_intersect_key($section, array_flip(static::CONNECTION_KEYS)) !== [];

    if (!$is_set) {
      $connection = $this->drushConnection->find([$directory, File::cwd()]);

      if ($connection === NULL) {
        throw new ConfigException(sprintf('No database connection is set, and Drush is not in "%s/vendor/bin" or in the same place in the current directory. %s', $directory, static::CONNECTION_HELP));
      }

      // Each driver option in the configuration wins over the one of the site.
      if (isset($connection['driver_options'])) {
        $connection['driver_options'] = (array) ($section['driver_options'] ?? []) + (array) $connection['driver_options'];
      }

      // The compiler has already run, so "%env()%" in a password stays as text.
      $config->set('database', $connection + $section);
    }
    elseif (!isset($section['name'])) {
      throw new ConfigException('The database connection has no database name. ' . static::CONNECTION_HELP);
    }
  }

  /**
   * Load the gdpr-dump configuration of a preset.
   *
   * @return array<string, mixed>
   *   The configuration.
   */
  protected function loadPreset(string $name): array {
    // The gdpr-dump loader cannot find a file inside a PHAR by its path.
    /** @var array<string, mixed> $config */
    $config = Yaml::parse(File::read(dirname(__DIR__, 2) . '/resources/presets/' . $name . '.yml'));

    return $config;
  }

  /**
   * Check that the merged configuration still has every rule of the preset.
   *
   * A merge with an empty key, such as "tables:" with all lines under it
   * commented out, removes everything that the preset has under the key.
   *
   * @param array<mixed> $preset_rules
   *   The gdpr-dump configuration of the preset.
   * @param array<mixed> $rules
   *   The merged configuration.
   * @param string $path
   *   Where the rules are in the configuration. Empty for the top level.
   */
  protected function checkPresetRules(array $preset_rules, array $rules, string $path = ''): void {
    foreach ($preset_rules as $key => $preset_rule) {
      $key_path = ltrim($path . '.' . $key, '.');

      if (!array_key_exists($key, $rules)) {
        throw new ConfigException(sprintf('An empty key in the gdpr-dump configuration removes "%s" of the preset. Delete the empty key. To switch a rule off, use "disabled: true" for a column or "truncate: false" for a table.', $key_path));
      }

      $rule = $rules[$key];

      // Another converter ignores the parameters of the preset's one.
      if (is_array($preset_rule) && is_array($rule) && ($preset_rule['converter'] ?? NULL) === ($rule['converter'] ?? NULL)) {
        $this->checkPresetRules($preset_rule, $rule, $key_path);
      }
    }
  }

  /**
   * Load the configurations that the rules extend.
   */
  protected function loadParents(ContainerInterface $container, Config $config, mixed $parents, string $directory): void {
    $parents = is_array($parents) ? $parents : [$parents];

    foreach ($parents as $parent) {
      if (!is_string($parent) || $parent === '') {
        throw new ConfigException('"extends" in the gdpr-dump configuration must be a path or a list of paths.');
      }
    }

    // The public method reads the list of parents only from a file. This one
    // takes the list, and loads each file once, however many others extend it.
    $loader = $container->get('config.loader');
    (new \ReflectionMethod(ConfigLoader::class, 'loadParentFiles'))->invoke($loader, $parents, $config, $directory);
  }

  /**
   * Change a section of the configuration.
   *
   * A section that isn't a map stays unchanged, for the validation to refuse.
   *
   * @param \Smile\GdprDump\Config\Config $config
   *   The configuration.
   * @param string $key
   *   The key of the section.
   * @param \Closure(array<mixed>): array<mixed> $override
   *   Returns the new section for the current one.
   */
  protected function overrideSection(Config $config, string $key, \Closure $override): void {
    $section = $config->has($key) ? $config->get($key) : [];

    if (is_array($section)) {
      $config->set($key, $override($section));
    }
  }

  /**
   * Check the configuration against the gdpr-dump schema.
   */
  protected function validate(Config $config): void {
    $schema = dirname((string) (new \ReflectionClass(AppKernel::class))->getFileName(), 2) . '/app/config/schema.json';
    $result = (new JsonSchemaValidator($schema))->validate($config->toArray());

    if (!$result->isValid()) {
      throw new ConfigException("The following errors were detected:\n  - " . implode("\n  - ", $result->getMessages()));
    }
  }

  /**
   * Check the configuration against the database, without writing anything.
   */
  protected function check(DumperInterface $dumper, Config $config, ?string $preset): void {
    // The dumper replaces the table patterns with the names of the tables.
    $resolved_config = clone $config;

    try {
      $dumper->dump($resolved_config, TRUE);
      $this->checkPresetTable($resolved_config, $preset);
      $this->checkOverlappingPatterns($config, $resolved_config);
      $this->checkBinaryColumns($resolved_config);
    }
    catch (DatabaseException | \PDOException | \ErrorException $exception) {
      throw new ExportException($exception->getMessage(), 0, $exception);
    }
    catch (ConfigException $exception) {
      throw $exception;
    }
    catch (\Throwable $exception) {
      throw new ConfigException($exception->getMessage(), 0, $exception);
    }
  }

  /**
   * Check that the database is of the kind that the preset is for.
   *
   * Rules for missing tables are ignored, so with other table names the dump
   * would have the real data.
   */
  protected function checkPresetTable(Config $resolved_config, ?string $preset): void {
    if ($preset === NULL) {
      return;
    }

    $table = static::PRESET_TABLES[$preset];

    if (!array_key_exists($table, (array) $resolved_config->get('tables'))) {
      throw new ConfigException(sprintf('The database has no "%s" table, so the preset "%s" does not match it. Remove the preset from the profile, and write the rules for the tables of this database.', $table, $preset));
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
    /** @var array<string, array{converters?: array<string, array{disabled?: bool}>}> $rules */
    $rules = (array) $config->get('tables');
    /** @var array<string, array{converters?: array<string, mixed>, truncate?: bool}> $tables */
    $tables = (array) $resolved_config->get('tables');

    foreach ($rules as $pattern => $rule) {
      $converters = array_filter($rule['converters'] ?? [], static fn(array $converter): bool => !($converter['disabled'] ?? FALSE));

      foreach ($tables as $table => $resolved_rule) {
        if ($resolved_rule['truncate'] ?? FALSE) {
          continue;
        }

        $unused = array_diff_key($converters, $resolved_rule['converters'] ?? []);

        // gdpr-dump matches the patterns with the same function.
        // phpcs:ignore Drupal.Functions.DiscouragedFunctions.Discouraged
        if ($unused !== [] && fnmatch((string) $pattern, (string) $table)) {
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
  protected function checkBinaryColumns(Config $config): void {
    $settings = (array) $config->get('dump');

    if ($settings['hex_blob'] !== TRUE) {
      return;
    }

    $connection = (new DatabaseFactory())->create($config)->getConnection();
    $columns = $connection->fetchAllNumeric('SELECT TABLE_NAME, COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND DATA_TYPE IN (?) ORDER BY TABLE_NAME, ORDINAL_POSITION', [static::BINARY_TYPES], [ArrayParameterType::STRING]);
    $connection->close();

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
   * Write the dump.
   */
  protected function dump(DumperInterface $dumper, Config $config, DumpTarget $target): void {
    /** @var array{compress?: string} $settings */
    $settings = (array) $config->get('dump');

    try {
      // The library ignores failed writes when it compresses, so the target
      // compresses the dump.
      $config->set('dump', ['output' => $target->open($settings['compress'] ?? 'none'), 'compress' => 'none'] + $settings);
      $dumper->dump($config);
      $target->commit();
    }
    catch (\Throwable $exception) {
      // The date converters quote the value that they can't read.
      $message = preg_replace('/(Failed to convert the value) ".*" (to a date\.)$/s', '$1 "***" $2', $exception->getMessage());

      throw new ExportException((string) $message, 0, $exception);
    }
    finally {
      $target->close();
    }
  }

  /**
   * Create the report of a complete dump.
   *
   * @param \Smile\GdprDump\Config\Config $config
   *   The configuration after the dump. The dumper has replaced the table
   *   patterns in it with the names of the tables.
   */
  protected function createReport(Config $config): Report {
    $dumper_config = new DumperConfig($config);
    $included = $dumper_config->getIncludedTables();
    $excluded = $dumper_config->getExcludedTables();
    $without_data = [];
    $with_rules = [];

    foreach ($dumper_config->getTablesConfig()->all() as $table) {
      $name = $table->getName();

      // A table that is not in the dump has no place in the report.
      if (in_array($name, $excluded, TRUE) || ($included !== [] && !in_array($name, $included, TRUE))) {
        continue;
      }

      if ($table->getLimit() === 0) {
        $without_data[$name] = [];
      }
      elseif ($table->getConverters() !== []) {
        $with_rules[$name] = array_map(strval(...), array_keys($table->getConverters()));
      }
    }

    return (new Report())->addNames('Tables without data', $without_data)->addNames('Tables with rules', $with_rules);
  }

  /**
   * Hide the database URL in a message, because it can contain a password.
   */
  protected function hideDatabaseUrl(string $message, Config $config): string {
    $database = $config->get('database');
    $url = is_array($database) ? $database['url'] ?? NULL : NULL;

    return is_string($url) && $url !== '' ? str_replace($url, '***', $message) : $message;
  }

}
