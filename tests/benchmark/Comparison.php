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
   * Create a comparison.
   *
   * @param \DrevOps\Sanitizer\Tests\Benchmark\Results $head
   *   The results of the revision with the change.
   * @param \DrevOps\Sanitizer\Tests\Benchmark\Results|null $base
   *   The results of the revision to compare with, or NULL to only show the
   *   results of the head.
   */
  public function __construct(protected Results $head, protected ?Results $base = NULL) {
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
