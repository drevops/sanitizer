<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Rule;

/**
 * A replacement with its parameters, as the configuration has it.
 */
readonly class Rule {

  /**
   * Create a rule.
   *
   * @param \DrevOps\Sanitizer\Database\Rule\ReplacementName $name
   *   The replacement.
   * @param array<string, mixed> $parameters
   *   The checked parameters, keyed by their name.
   * @param array<array-key, \DrevOps\Sanitizer\Database\Rule\Rule> $values
   *   The rules for the values inside JSON or serialized PHP, keyed by path.
   * @param array<array-key, list<string|null>> $when
   *   The values that columns of the row need to have, keyed by the column.
   *   Empty for a rule that fits every row.
   */
  public function __construct(
    public ReplacementName $name,
    public array $parameters = [],
    public array $values = [],
    public array $when = [],
  ) {}

}
