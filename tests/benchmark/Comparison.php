<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Benchmark;

/**
 * Compares the results of 2 revisions and finds the regressions.
 */
class Comparison {

  /**
   * How much slower a benchmark can be, in percent.
   *
   * This is above the difference between 2 measurements of the same code.
   */
  public const float TIME_THRESHOLD = 10;

  /**
   * How much more memory a benchmark can use, in percent.
   */
  public const float MEMORY_THRESHOLD = 5;

  /**
   * The benchmarks that copy the same data, keyed by the one without Sanitizer.
   *
   * Each one has the name of the program, and the benchmarks of the exports
   * that replace nothing and that replace data. All copy every row or file.
   */
  protected const array REFERENCES = [
    'Dump with mysqldump' => ['mysqldump', 'Export without rules', 'Export with replacements'],
    'Copy with cp' => ['cp', 'Export files without changes', 'Export files with dummies'],
  ];

  /**
   * Create a comparison.
   *
   * @param \DrevOps\Sanitizer\Tests\Benchmark\Results $head
   *   The results of the revision with the change.
   * @param \DrevOps\Sanitizer\Tests\Benchmark\Results|null $base
   *   The results of the revision to compare with, or NULL to only show the
   *   results of the head.
   * @param \DrevOps\Sanitizer\Tests\Benchmark\Results|null $references
   *   The results of the copies without Sanitizer, or NULL without them.
   */
  public function __construct(protected Results $head, protected ?Results $base = NULL, protected ?Results $references = NULL) {
  }

  /**
   * Get what became slower or uses more memory by more than its threshold.
   *
   * @return list<string>
   *   A message for each regression.
   */
  public function getRegressions(): array {
    $regressions = [];

    foreach ($this->head->getNames() as $name) {
      $time = $this->getChange($this->base?->getTime($name), $this->head->getTime($name));
      $memory = $this->getChange($this->base?->getMemory($name), $this->head->getMemory($name));

      if ($time > static::TIME_THRESHOLD) {
        $regressions[] = sprintf('%s: %.1f%% slower, and the limit is %d%%.', $name, $time, static::TIME_THRESHOLD);
      }

      if ($memory > static::MEMORY_THRESHOLD) {
        $regressions[] = sprintf('%s: %.1f%% more memory, and the limit is %d%%.', $name, $memory, static::MEMORY_THRESHOLD);
      }
    }

    return $regressions;
  }

  /**
   * Get the results as a Markdown table.
   *
   * @return list<string>
   *   The lines of the table.
   */
  public function getTable(): array {
    if (!$this->base instanceof Results) {
      $lines = ['| Benchmark | Time | Peak memory |', '|---|--:|--:|'];

      foreach ($this->head->getNames() as $name) {
        $lines[] = sprintf('| %s | %s | %s |', $name, $this->formatTime($this->head->getTime($name)), $this->formatMemory($this->head->getMemory($name)));
      }

      return $lines;
    }

    $lines = ['| Benchmark | Time before | Time after | Change | Memory before | Memory after | Change |', '|---|--:|--:|--:|--:|--:|--:|'];

    foreach ($this->head->getNames() as $name) {
      [$time_before, $time_after] = [$this->base->getTime($name), $this->head->getTime($name)];
      [$memory_before, $memory_after] = [$this->base->getMemory($name), $this->head->getMemory($name)];
      $lines[] = '| ' . implode(' | ', [
        $name,
        $this->formatTime($time_before),
        $this->formatTime($time_after),
        $this->formatChange($this->getChange($time_before, $time_after), static::TIME_THRESHOLD),
        $this->formatMemory($memory_before),
        $this->formatMemory($memory_after),
        $this->formatChange($this->getChange($memory_before, $memory_after), static::MEMORY_THRESHOLD),
      ]) . ' |';
    }

    return $lines;
  }

  /**
   * Get the times of the head next to the times without Sanitizer.
   *
   * @return list<string>
   *   The lines of a Markdown table, or an empty list without a result.
   */
  public function getReferenceTable(): array {
    if (!$this->references instanceof Results) {
      return [];
    }

    $lines = [];

    foreach ($this->references->getNames() as $name) {
      [$method, $data] = explode(': ', $name, 2);
      [$program, $without_changes, $with_changes] = static::REFERENCES[$method];
      $reference = $this->references->getTime($name);
      $lines[] = '| ' . implode(' | ', [
        $data,
        sprintf('`%s`: %s', $program, $this->formatTime($reference)),
        $this->formatRatio($reference, $this->head->getTime($without_changes . ': ' . $data)),
        $this->formatRatio($reference, $this->head->getTime($with_changes . ': ' . $data)),
      ]) . ' |';
    }

    return $lines === [] ? [] : ['| Data | Without Sanitizer | Sanitizer, nothing replaced | Sanitizer, data replaced |', '|---|--:|--:|--:|', ...$lines];
  }

  /**
   * Format a time, and how many times the reference it is.
   */
  protected function formatRatio(?float $reference, ?float $time): string {
    return $this->formatTime($time) . ($reference === NULL || $time === NULL || $reference <= 0.0 ? '' : sprintf(' (%.1fx)', $time / $reference));
  }

  /**
   * Get the change in percent with 1 decimal, or NULL without a base.
   */
  protected function getChange(?float $before, ?float $after): ?float {
    return $before === NULL || $after === NULL || $before <= 0.0 ? NULL : round(($after / $before - 1) * 100, 1);
  }

  /**
   * Format a change, and mark it when it is above the threshold.
   */
  protected function formatChange(?float $change, float $threshold): string {
    return $change === NULL ? 'new' : sprintf('%s%+.1f%%', $change > $threshold ? '❌ ' : '', $change);
  }

  /**
   * Format a time in seconds.
   */
  protected function formatTime(?float $time): string {
    return match (TRUE) {
      $time === NULL => '-',
      $time < 1 => sprintf('%.1f ms', $time * 1000),
      default => sprintf('%.2f s', $time),
    };
  }

  /**
   * Format a number of bytes.
   */
  protected function formatMemory(?float $memory): string {
    return $memory === NULL ? '-' : sprintf('%.1f MB', $memory / 1e6);
  }

}
