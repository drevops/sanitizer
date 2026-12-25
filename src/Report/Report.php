<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Report;

/**
 * What a complete run did, in names and numbers.
 *
 * The report is shown to the user, so it never contains credentials or values
 * from the source data.
 */
class Report {

  /**
   * The lines of the report.
   *
   * @var list<string>
   */
  protected array $lines = [];

  /**
   * Add a number.
   */
  public function addCount(string $label, int $count): static {
    $this->lines[] = sprintf('%s: %d', $label, $count);

    return $this;
  }

  /**
   * Add a sorted list of names, after their number.
   *
   * @param string $label
   *   What the names are.
   * @param array<array-key, list<string>> $names
   *   The names of the parts of each item, such as the columns of a table,
   *   keyed by the name of the item. An item without parts has an empty list.
   */
  public function addNames(string $label, array $names): static {
    $this->addCount($label, count($names));
    ksort($names, SORT_STRING);

    foreach ($names as $name => $parts) {
      sort($parts, SORT_STRING);
      $this->lines[] = '  ' . $name . ($parts === [] ? '' : ': ' . implode(', ', $parts));
    }

    return $this;
  }

  /**
   * Get the lines of the report.
   *
   * @return list<string>
   *   The lines, as plain text.
   */
  public function getLines(): array {
    return $this->lines;
  }

}
