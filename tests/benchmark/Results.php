<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Benchmark;

use AlexSkrypnyk\File\File;

/**
 * The results of 1 revision, collected from several runs of PHPBench.
 */
class Results {

  /**
   * The measured times in seconds, keyed by the name of the benchmark.
   *
   * @var array<string, non-empty-list<float>>
   */
  protected array $times = [];

  /**
   * The measured peaks of memory in bytes, keyed by the name of the benchmark.
   *
   * @var array<string, non-empty-list<float>>
   */
  protected array $memory = [];

  /**
   * The first error of each failed benchmark, keyed by its name.
   *
   * @var array<string, string>
   */
  protected array $errors = [];

  /**
   * Add the results of a run.
   *
   * @param string $file
   *   Path to the XML file that PHPBench wrote.
   */
  public function addFile(string $file): void {
    $document = new \SimpleXMLElement(File::read($file));

    foreach ($document->xpath('//variant') ?: [] as $variant) {
      $subject = $variant->xpath('..')[0] ?? NULL;
      $name = $this->createName((string) ($subject['name'] ?? ''), (string) $variant->{'parameter-set'}['name']);

      if (isset($variant->errors)) {
        $this->errors[$name] ??= trim((string) $variant->errors->error[0]);
      }

      foreach ($variant->iteration as $iteration) {
        // PHPBench measures the time in microseconds.
        $this->times[$name][] = (float) $iteration['time-net'] / (int) $iteration['time-revs'] / 1e6;
        $this->memory[$name][] = (float) $iteration['mem-peak'];
      }
    }
  }

  /**
   * Get the names of the benchmarks that have a result.
   *
   * @return list<string>
   *   The names.
   */
  public function getNames(): array {
    return array_keys(array_diff_key($this->times, $this->errors));
  }

  /**
   * Get the errors of the failed benchmarks, keyed by their names.
   *
   * @return array<string, string>
   *   The errors.
   */
  public function getErrors(): array {
    return $this->errors;
  }

  /**
   * Get the median time of a benchmark in seconds.
   *
   * @return float|null
   *   The time, or NULL without a result.
   */
  public function getTime(string $name): ?float {
    return $this->getMedian($name, $this->times);
  }

  /**
   * Get the median peak of memory of a benchmark in bytes.
   *
   * @return float|null
   *   The memory, or NULL without a result.
   */
  public function getMemory(string $name): ?float {
    return $this->getMedian($name, $this->memory);
  }

  /**
   * Create a readable name, such as "Export without rules: small, 10 MB".
   */
  protected function createName(string $method, string $parameters): string {
    $words = strtolower((string) preg_replace('/(?<!^)[A-Z]/', ' $0', (string) preg_replace('/^bench/', '', $method)));

    return ucfirst(str_replace('drupal', 'Drupal', $words)) . ($parameters === '' ? '' : ': ' . $parameters);
  }

  /**
   * Get the median of the values of a benchmark.
   *
   * @param string $name
   *   The name of the benchmark.
   * @param array<string, non-empty-list<float>> $values
   *   The values of all benchmarks.
   */
  protected function getMedian(string $name, array $values): ?float {
    if (!isset($values[$name]) || isset($this->errors[$name])) {
      return NULL;
    }

    $sorted = $values[$name];
    sort($sorted);
    $middle = intdiv(count($sorted), 2);

    return count($sorted) % 2 === 1 ? $sorted[$middle] : ($sorted[$middle - 1] + $sorted[$middle]) / 2;
  }

}
