<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Rule;

use DrevOps\Sanitizer\Config\ConfigException;
use DrevOps\Sanitizer\Database\Dump\TableMode;
use DrevOps\Sanitizer\Database\Number;
use DrevOps\Sanitizer\Database\Replacement\FakerValue;
use DrevOps\Sanitizer\Database\Replacement\Template;

/**
 * Reads the "tables" section of a configuration.
 *
 * Checks everything that needs no database. The messages have names from the
 * configuration, and never the value of a parameter or a condition.
 */
class RuleParser {

  /**
   * Matches a quoted text, a quoted name or a comment in SQL.
   *
   * The server runs the content of a comment that starts with an exclamation
   * mark, so it is not matched.
   */
  protected const string SQL_WITHOUT_CODE = <<<'REGEX'
    ~'(?:[^'\\]|\\.|'')*+'|"(?:[^"\\]|\\.|"")*+"|`(?:[^`]|``)*+`|/\*(?!M?!).*?\*/|(?:\#|--(?=\s|$))[^\n]*~s
    REGEX;

  /**
   * The words for what a dump has of a table.
   */
  protected const array MODES = [
    'keep' => TableMode::Copy,
    'structure' => TableMode::Structure,
    'exclude' => TableMode::Exclude,
  ];

  /**
   * What to write in place of a key of gdpr-dump, keyed by that key.
   */
  public const array OTHER_KEYS = [
    'gdpr_dump' => 'Write the rules under "tables"',
    'converters' => 'Write "columns"',
    'converter' => 'Write "replace"',
    'parameters' => 'Write the parameters beside "replace"',
    'disabled' => 'Write "keep" as the rule',
    'condition' => 'Write a list of rules with "when"',
    'skip_conversion_if' => 'Write a list of rules with "when" for each column',
    'unique' => 'Use "template" with the ID of the row',
    'truncate' => 'Write "structure" as the mode of the table',
    'limit' => 'Use "where"',
    'order_by' => 'Use "where"',
    'tables_blacklist' => 'Write "exclude" as the mode of each table',
    'tables_whitelist' => 'Write "exclude" for "*", and "mode: keep" for each table',
    'extends' => 'Use "preset"',
    'variables' => 'Use a subquery in "where"',
    'database' => 'Set the connection with the options or variables',
    'dump' => 'The settings of the dump are fixed',
  ];

  /**
   * Read the entries.
   *
   * @param array<array-key, mixed> $tables
   *   The content of the section, keyed by table name or pattern.
   * @param string $path
   *   Where the section is in the file.
   *
   * @return list<\DrevOps\Sanitizer\Database\Rule\TableEntry>
   *   The entries.
   *
   * @throws \DrevOps\Sanitizer\Config\ConfigException
   *   When an entry is wrong.
   */
  public function parse(array $tables, string $path): array {
    $entries = [];

    foreach ($tables as $pattern => $entry) {
      $pattern = (string) $pattern;
      $entries[] = $this->parseEntry($pattern, $entry, $path . '.' . $pattern);
    }

    return $entries;
  }

  /**
   * Check that a map has only known keys.
   *
   * @param array<array-key, mixed> $map
   *   The map.
   * @param list<string> $known_keys
   *   The keys that the map can have.
   * @param string $path
   *   Where the map is in the file. Empty for the top level.
   */
  public static function checkKeys(array $map, array $known_keys, string $path): void {
    foreach (array_keys($map) as $key) {
      if (in_array($key, $known_keys, TRUE)) {
        continue;
      }

      $location = $path === '' ? 'at the top level of the configuration file' : sprintf('in "%s"', $path);
      $hint = isset(self::OTHER_KEYS[$key]) ? sprintf(' "%s" is a key of gdpr-dump. %s.', $key, self::OTHER_KEYS[$key]) : '';

      throw new ConfigException(sprintf('Unknown key "%s" %s. Known keys: %s.%s', $key, $location, implode(', ', $known_keys), $hint));
    }
  }

  /**
   * Read the entry of a table name or pattern.
   */
  protected function parseEntry(string $pattern, mixed $entry, string $path): TableEntry {
    if ($pattern === '') {
      throw new ConfigException(sprintf('An entry in "%s" has an empty table name.', rtrim($path, '.')));
    }

    if (is_string($entry)) {
      return new TableEntry($pattern, $this->parseMode($entry, $path));
    }

    if (!$this->isMap($entry)) {
      throw new ConfigException(sprintf('"%s" must be a map, or 1 of the words %s.', $path, implode(', ', array_keys(static::MODES))));
    }

    static::checkKeys($entry, ['mode', 'where', 'columns'], $path);
    $where = NULL;

    if (array_key_exists('where', $entry)) {
      $where = $this->getText($entry['where'], $path . '.where');

      // The server reads it as a place for a value that nothing fills.
      if (str_contains((string) preg_replace(static::SQL_WITHOUT_CODE, ' ', $where), '?')) {
        throw new ConfigException(sprintf('"%s" has a "?" outside quotes and comments.', $path . '.where'));
      }
    }

    $columns = [];

    if (array_key_exists('columns', $entry)) {
      if (!$this->isMap($entry['columns'])) {
        throw new ConfigException(sprintf('"%s" must be a map of columns.', $path . '.columns'));
      }

      foreach ($entry['columns'] as $column => $rules) {
        $columns[$column] = $this->parseRules($rules, $path . '.columns.' . $column);
      }
    }

    return new TableEntry($pattern, array_key_exists('mode', $entry) ? $this->parseMode($entry['mode'], $path . '.mode') : NULL, $where, $columns);
  }

  /**
   * Read the mode of a table.
   */
  protected function parseMode(mixed $mode, string $path): TableMode {
    return (is_string($mode) ? static::MODES[$mode] ?? NULL : NULL) ?? throw new ConfigException(sprintf('"%s" must be 1 of the words %s.', $path, implode(', ', array_keys(static::MODES))));
  }

  /**
   * Read the rule of a column, or its list of rules.
   *
   * @return list<\DrevOps\Sanitizer\Database\Rule\Rule>
   *   The rules.
   */
  protected function parseRules(mixed $rules, string $path): array {
    if (!is_array($rules) || $rules === [] || !array_is_list($rules)) {
      $rule = $this->parseRule($rules, $path);

      if ($rule->when !== []) {
        throw new ConfigException(sprintf('"%s" has "when" outside a list. Write a list of rules, and end it with a rule for all other rows.', $path));
      }

      return [$rule];
    }

    $parsed = [];

    foreach ($rules as $index => $rule) {
      $rule_path = $path . '.' . $index;
      $parsed[] = $this->parseRule($rule, $rule_path);
      $is_last = $index === array_key_last($rules);

      if ($is_last && $parsed[$index]->when !== []) {
        throw new ConfigException(sprintf('"%s" is the last rule of its list, so it cannot have "when".', $rule_path));
      }

      if (!$is_last && $parsed[$index]->when === []) {
        throw new ConfigException(sprintf('"%s" needs "when", because the rules after it would never be used.', $rule_path));
      }
    }

    return $parsed;
  }

  /**
   * Read 1 rule.
   */
  protected function parseRule(mixed $rule, string $path, bool $is_nested = FALSE): Rule {
    if (is_string($rule)) {
      $rule = ['replace' => $rule];
    }

    if (!$this->isMap($rule) || $rule === []) {
      throw new ConfigException(sprintf('"%s" must be the name of a replacement, or a map with "replace".', $path));
    }

    if (!array_key_exists('replace', $rule)) {
      if (array_intersect_key($rule, static::OTHER_KEYS) !== []) {
        static::checkKeys($rule, ['replace', 'when'], $path);
      }

      throw new ConfigException(sprintf('"%s" has no "replace" key.', $path));
    }

    $name = is_string($rule['replace']) ? ReplacementName::tryFrom($rule['replace']) : NULL;

    if ($name === NULL) {
      $known_names = implode(', ', array_column(ReplacementName::cases(), 'value'));

      throw new ConfigException(is_string($rule['replace']) ? sprintf('Unknown replacement "%s" in "%s". Known replacements: %s.', $rule['replace'], $path, $known_names) : sprintf('"%s" must be the name of a replacement: %s.', $path . '.replace', $known_names));
    }

    if ($is_nested && $name->isStructured()) {
      throw new ConfigException(sprintf('"%s" cannot use "%s" inside another structure.', $path, $name->value));
    }

    if ($is_nested && array_key_exists('when', $rule)) {
      throw new ConfigException(sprintf('"%s" cannot have "when". Write it for the column.', $path));
    }

    $known_parameters = $name->getParameters();
    static::checkKeys($rule, ['replace', ...array_keys($known_parameters), ...($is_nested ? [] : ['when'])], $path);

    foreach (array_keys(array_filter($known_parameters)) as $parameter) {
      if (!array_key_exists($parameter, $rule)) {
        throw new ConfigException(sprintf('"%s" has no "%s", which "%s" needs.', $path, $parameter, $name->value));
      }
    }

    $when = array_key_exists('when', $rule) ? $this->parseWhen($rule['when'], $path . '.when') : [];
    $values = $name->isStructured() ? $this->parseValues($rule['values'], $path . '.values') : [];

    return new Rule($name, $this->parseParameters($name, $rule, $path), $values, $when);
  }

  /**
   * Read the parameters of a rule, except the rules inside a structure.
   *
   * @param \DrevOps\Sanitizer\Database\Rule\ReplacementName $name
   *   The replacement.
   * @param array<array-key, mixed> $rule
   *   The rule.
   * @param string $path
   *   Where the rule is in the file.
   *
   * @return array<string, mixed>
   *   The parameters.
   */
  protected function parseParameters(ReplacementName $name, array $rule, string $path): array {
    switch ($name) {
      case ReplacementName::SetValue:
        if (!is_string($rule['value']) && !is_int($rule['value']) && !is_float($rule['value'])) {
          throw new ConfigException(sprintf('"%s" must be a text or a number. A date needs quotes.', $path . '.value'));
        }

        return ['value' => $rule['value']];

      case ReplacementName::Template:
        $text = $this->getText($rule['text'], $path . '.text');

        return ['parts' => Template::parse($text) ?? throw new ConfigException(sprintf('"%s" has a brace without its pair. Write "{column}" for a column, and "{{" or "}}" for a brace.', $path . '.text'))];

      case ReplacementName::Faker:
        $formatter = $this->getText($rule['formatter'], $path . '.formatter');
        $arguments = array_key_exists('arguments', $rule) ? $rule['arguments'] : [];

        if (!is_array($arguments) || !array_is_list($arguments) || $this->hasObject($arguments)) {
          throw new ConfigException(sprintf('"%s" must be a list. A date in it needs quotes.', $path . '.arguments'));
        }

        try {
          new FakerValue($formatter, $arguments);
        }
        catch (\InvalidArgumentException $exception) {
          throw new ConfigException(sprintf('The formatter "%s" in "%s" %s.', $formatter, $path, $exception->getMessage()), 0, $exception);
        }

        return ['formatter' => $formatter, 'arguments' => $arguments];

      default:
        return [];
    }
  }

  /**
   * Read the rules for the values inside a structure.
   *
   * @return array<array-key, \DrevOps\Sanitizer\Database\Rule\Rule>
   *   The rules, keyed by path and sorted.
   */
  protected function parseValues(mixed $values, string $path): array {
    // YAML gives the same value for a list and for a map with the path "0".
    if (!is_array($values) || $values === []) {
      throw new ConfigException(sprintf('"%s" must be a map with at least 1 path.', $path));
    }

    $rules = [];

    foreach ($values as $value_path => $rule) {
      if (in_array('', explode('.', (string) $value_path), TRUE)) {
        throw new ConfigException(sprintf('The path "%s" in "%s" has an empty key.', $value_path, $path));
      }

      $rules[$value_path] = $this->parseRule($rule, $path . '.' . $value_path, TRUE);
    }

    ksort($rules, SORT_STRING);

    return $rules;
  }

  /**
   * Read the condition of a rule.
   *
   * @return array<array-key, list<string|null>>
   *   The values, keyed by column and sorted.
   */
  protected function parseWhen(mixed $when, string $path): array {
    if (!$this->isMap($when) || $when === []) {
      throw new ConfigException(sprintf('"%s" must be a map with at least 1 column.', $path));
    }

    $conditions = [];

    foreach ($when as $column => $values) {
      $values = is_array($values) ? $values : [$values];

      if ($values === [] || !array_is_list($values)) {
        throw new ConfigException(sprintf('"%s" must be a value or a list of values.', $path . '.' . $column));
      }

      $conditions[$column] = array_map(static fn(mixed $value): ?string => match (TRUE) {
        $value === NULL, is_string($value) => $value,
        is_int($value) => (string) $value,
        is_float($value) => Number::format($value),
        default => throw new ConfigException(sprintf('"%s" has a value that is not a text, a number or null. A date needs quotes, and a boolean is 0 or 1.', $path . '.' . $column)),
      }, $values);
      // NULL and an empty text are different values.
      usort($conditions[$column], static fn(?string $a, ?string $b): int => ($a !== NULL) <=> ($b !== NULL) ?: strcmp((string) $a, (string) $b));
    }

    ksort($conditions, SORT_STRING);

    return $conditions;
  }

  /**
   * Get a text that isn't empty.
   */
  protected function getText(mixed $value, string $path): string {
    return is_string($value) && trim($value) !== '' ? $value : throw new ConfigException(sprintf('"%s" must be a text value.', $path));
  }

  /**
   * Check if a value is a map. An empty one is also a list.
   *
   * @phpstan-assert-if-true array<array-key, mixed> $value
   */
  protected function isMap(mixed $value): bool {
    return is_array($value) && ($value === [] || !array_is_list($value));
  }

  /**
   * Check if a list has an object, such as a date without quotes.
   *
   * @param array<array-key, mixed> $values
   *   The list.
   */
  protected function hasObject(array $values): bool {
    return array_any($values, fn(mixed $value): bool => is_object($value) || (is_array($value) && $this->hasObject($value)));
  }

}
