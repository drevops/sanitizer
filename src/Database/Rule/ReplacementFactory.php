<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Rule;

use DrevOps\Sanitizer\Config\ConfigException;
use DrevOps\Sanitizer\Database\Dump\Column;
use DrevOps\Sanitizer\Database\Dump\ColumnType;
use DrevOps\Sanitizer\Database\Dump\Table;
use DrevOps\Sanitizer\Database\Number;
use DrevOps\Sanitizer\Database\Replacement\FakerValue;
use DrevOps\Sanitizer\Database\Replacement\JsonData;
use DrevOps\Sanitizer\Database\Replacement\Keep;
use DrevOps\Sanitizer\Database\Replacement\RandomizeEmail;
use DrevOps\Sanitizer\Database\Replacement\RandomizeNumber;
use DrevOps\Sanitizer\Database\Replacement\RandomizeText;
use DrevOps\Sanitizer\Database\Replacement\ReplacementInterface;
use DrevOps\Sanitizer\Database\Replacement\SerializedData;
use DrevOps\Sanitizer\Database\Replacement\SetNull;
use DrevOps\Sanitizer\Database\Replacement\SetValue;
use DrevOps\Sanitizer\Database\Replacement\Template;

/**
 * Turns the rules of 1 table into replacements.
 *
 * Checks that each rule fits its column, and that the other columns it uses
 * can be used.
 */
class ReplacementFactory {

  /**
   * The replacements whose new value may not fit the column.
   */
  protected const array CHECKED_REPLACEMENTS = [
    ReplacementName::Template,
    ReplacementName::Faker,
    ReplacementName::JsonData,
    ReplacementName::SerializedData,
  ];

  /**
   * Create a factory.
   *
   * @param \DrevOps\Sanitizer\Database\Dump\Table $table
   *   The table.
   * @param array<array-key, list<\DrevOps\Sanitizer\Database\Rule\Rule>> $rules
   *   The rules, keyed by column.
   * @param \DrevOps\Sanitizer\Database\Rule\ValueChecker $checker
   *   Checks the values.
   */
  public function __construct(protected Table $table, protected array $rules, protected ValueChecker $checker = new ValueChecker()) {}

  /**
   * Create the replacers of the columns.
   *
   * @return array<int, \DrevOps\Sanitizer\Database\Rule\ColumnReplacer>
   *   The replacers, keyed by the index of the column in a row.
   *
   * @throws \DrevOps\Sanitizer\Config\ConfigException
   *   When a rule can't be used.
   */
  public function create(): array {
    $replacers = [];

    foreach ($this->rules as $name => $rules) {
      $subject = sprintf('The rule for "%s.%s"', $this->table->name, $name);

      if (!$this->hasReplacement($name)) {
        foreach ($rules as $rule) {
          $this->createConditions($rule, $subject);
        }

        continue;
      }

      [$index, $column] = $this->findColumn((string) $name, $subject);
      $cases = [];

      foreach ($rules as $rule) {
        $is_checked = in_array($rule->name, static::CHECKED_REPLACEMENTS, TRUE);
        $cases[] = new ReplacementCase($this->createReplacement($rule, $column, $subject), $this->createConditions($rule, $subject), $is_checked);
      }

      $replacers[$index] = new ColumnReplacer($this->table->name, $column, $cases, $this->checker);
    }

    return $replacers;
  }

  /**
   * Check if a column has a rule that can change its value.
   */
  protected function hasReplacement(int|string $name): bool {
    return array_any($this->rules[$name] ?? [], static fn(Rule $rule): bool => $rule->name !== ReplacementName::Keep);
  }

  /**
   * Find a column that a row has a value for.
   *
   * @return array{int, \DrevOps\Sanitizer\Database\Dump\Column}
   *   The index of the column in a row, and the column.
   */
  protected function findColumn(string $name, string $subject): array {
    foreach ($this->table->columns as $index => $column) {
      if (Column::isSameName($column->name, $name)) {
        return [$index, $column];
      }
    }

    // The server fills it from other columns, which can have real data.
    if ($this->table->hasColumn($name)) {
      throw new ConfigException(sprintf('%s uses the generated column "%s". Use the columns that the server fills it from.', $subject, $name));
    }

    throw new ConfigException(sprintf('%s uses the column "%s", which the table does not have.', $subject, $name));
  }

  /**
   * Create the conditions of a rule.
   *
   * @return list<\DrevOps\Sanitizer\Database\Rule\Condition>
   *   The conditions.
   */
  protected function createConditions(Rule $rule, string $subject): array {
    $conditions = [];

    foreach ($rule->when as $name => $values) {
      [$index, $column] = $this->findColumn((string) $name, $subject);

      if ($column->type === ColumnType::Binary) {
        throw new ConfigException(sprintf('%s has the binary column "%s" in "when".', $subject, $name));
      }

      if ($column->type === ColumnType::Number && !array_all($values, static fn(?string $value): bool => $value === NULL || is_numeric($value))) {
        throw new ConfigException(sprintf('%s compares the number column "%s" with a text.', $subject, $name));
      }

      $conditions[] = new Condition($column, $index, $values);
    }

    return $conditions;
  }

  /**
   * Create a replacement.
   *
   * @param \DrevOps\Sanitizer\Database\Rule\Rule $rule
   *   The rule.
   * @param \DrevOps\Sanitizer\Database\Dump\Column|null $column
   *   The column, or NULL for a value inside JSON or serialized PHP.
   * @param string $subject
   *   The start of the messages.
   */
  protected function createReplacement(Rule $rule, ?Column $column, string $subject): ReplacementInterface {
    if ($column instanceof Column) {
      $this->checkType($rule->name, $column, $subject);
    }

    $max_length = $column->maxLength ?? PHP_INT_MAX;
    $is_binary = $column?->isBytes() ?? FALSE;

    return match ($rule->name) {
      ReplacementName::Keep => new Keep(),
      ReplacementName::SetNull => new SetNull(),
      ReplacementName::SetValue => $this->createSetValue($rule, $column, $subject),
      ReplacementName::Template => $this->createTemplate($rule, $column, $subject),
      ReplacementName::RandomizeText => new RandomizeText($max_length, $is_binary),
      ReplacementName::RandomizeEmail => new RandomizeEmail($max_length, $is_binary),
      ReplacementName::RandomizeNumber => new RandomizeNumber($column?->type === ColumnType::Number ? $this->checker->getMaxNumber($column) : NULL),
      ReplacementName::Faker => $this->createFaker($rule, $subject),
      ReplacementName::JsonData => new JsonData($this->createNested($rule, $subject), $max_length),
      ReplacementName::SerializedData => new SerializedData($this->createNested($rule, $subject), $max_length),
    };
  }

  /**
   * Check that a replacement can be used for the type of a column.
   */
  protected function checkType(ReplacementName $name, Column $column, string $subject): void {
    if ($name === ReplacementName::Keep) {
      return;
    }

    if ($name === ReplacementName::SetNull) {
      if (!$column->isNullable) {
        throw new ConfigException(sprintf('%s is "setNull", but the column cannot be NULL.', $subject));
      }

      return;
    }

    if ($column->isSpecialBinary()) {
      throw new ConfigException(sprintf('%s is "%s", but a column of the type "%s" can have only "setNull" or "keep".', $subject, $name->value, $column->dataType));
    }

    $is_text = $column->isText() || $column->isBytes();
    $is_supported = match ($name) {
      ReplacementName::RandomizeText, ReplacementName::RandomizeEmail, ReplacementName::SerializedData => $is_text,
      ReplacementName::RandomizeNumber => $is_text || $column->type === ColumnType::Number,
      ReplacementName::JsonData => $is_text || $column->dataType === 'json',
      default => TRUE,
    };

    if (!$is_supported) {
      throw new ConfigException(sprintf('%s is "%s", which does not work on a column of the type "%s".', $subject, $name->value, $column->dataType));
    }

    if ($name === ReplacementName::RandomizeEmail && $column->maxLength !== NULL && $column->maxLength < RandomizeEmail::MIN_COLUMN_LENGTH) {
      throw new ConfigException(sprintf('%s is "%s", but the column is too short for an address.', $subject, $name->value));
    }
  }

  /**
   * Create the replacement that writes a fixed value.
   */
  protected function createSetValue(Rule $rule, ?Column $column, string $subject): SetValue {
    /** @var string|int|float $value */
    $value = $rule->parameters['value'];
    $this->checkValue($column, is_float($value) ? Number::format($value) : (string) $value, $subject);

    return new SetValue($value);
  }

  /**
   * Create the replacement that writes values of other columns.
   */
  protected function createTemplate(Rule $rule, ?Column $column, string $subject): Template {
    /** @var list<array{string, bool}> $parts */
    $parts = $rule->parameters['parts'];
    $indexes = [];

    foreach ($parts as [$text, $is_column]) {
      if (!$is_column) {
        $indexes[] = $text;

        continue;
      }

      [$index, $other_column] = $this->findColumn($text, $subject);

      if ($other_column->type === ColumnType::Binary) {
        throw new ConfigException(sprintf('%s has the binary column "%s" in its template.', $subject, $text));
      }

      if ($this->hasReplacement($other_column->name)) {
        throw new ConfigException(sprintf('%s has "{%s}" in its template, but that column has a rule of its own. The template would write its real value.', $subject, $text));
      }

      $indexes[] = $index;
    }

    $fixed_text = implode('', array_filter($indexes, is_string(...)));

    // The values of the columns can only make a text longer. In a column of
    // another type, the fixed part alone doesn't have to be a valid value.
    if (!in_array(TRUE, array_column($parts, 1), TRUE) || $column?->isText() || $column?->isBytes()) {
      $this->checkValue($column, $fixed_text, $subject);
    }

    return new Template($indexes);
  }

  /**
   * Create the replacement that writes made-up values.
   */
  protected function createFaker(Rule $rule, string $subject): FakerValue {
    /** @var array{formatter: string, arguments: list<mixed>} $parameters */
    $parameters = $rule->parameters;

    try {
      return new FakerValue($parameters['formatter'], $parameters['arguments']);
    }
    catch (\InvalidArgumentException $exception) {
      throw new ConfigException(sprintf('%s has the formatter "%s", which %s.', $subject, $parameters['formatter'], $exception->getMessage()), 0, $exception);
    }
  }

  /**
   * Create the replacements for the values inside a structure.
   *
   * @return array<array-key, \DrevOps\Sanitizer\Database\Replacement\ReplacementInterface>
   *   The replacements, keyed by path.
   */
  protected function createNested(Rule $rule, string $subject): array {
    return array_map(fn(Rule $nested): ReplacementInterface => $this->createReplacement($nested, NULL, $subject), $rule->values);
  }

  /**
   * Check that a fixed value fits a column.
   */
  protected function checkValue(?Column $column, string $value, string $subject): void {
    $problem = $column instanceof Column ? $this->checker->getProblem($column, $value) : NULL;

    if ($problem !== NULL) {
      throw new ConfigException(sprintf('%s has a value that %s.', $subject, $problem));
    }
  }

}
