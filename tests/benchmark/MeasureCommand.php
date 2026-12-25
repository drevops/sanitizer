<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Benchmark;

use AlexSkrypnyk\File\File;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

/**
 * Measures the time and the peak memory of "mysqldump" and "export db".
 *
 * It prints a Markdown table with the median of all runs. It needs GNU time.
 */
class MeasureCommand extends Command {

  use ConnectionTrait;

  /**
   * The names of the measured dumps, keyed by the profile that makes them.
   *
   * "mysqldump" and "own-export" aren't profiles.
   */
  protected const array DUMPS = [
    'mysqldump' => '`mysqldump`',
    'no-rules' => '`export db` without rules',
    'own-export' => 'Own export without rules',
    'drupal' => '`export db` with the `drupal` preset',
    'table-random' => '1 table, random emails',
    'table-unique' => '1 table, random emails with `unique`',
    'table-row-id' => '1 table, emails with the row ID',
  ];

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    $this->setName('measure');
    $this->setDescription('Measure the time and memory of each kind of dump');
    $this->addOption('runs', NULL, InputOption::VALUE_REQUIRED, 'How many times to make each dump', '3');
    $this->addOption('directory', NULL, InputOption::VALUE_REQUIRED, 'The directory to write the dumps to. Each one is removed after its run', '/dumps');
  }

  /**
   * {@inheritdoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output): int {
    $runs = $input->getOption('runs');
    $directory = $input->getOption('directory');

    if (!is_string($runs) || !ctype_digit($runs) || (int) $runs < 1) {
      throw new \InvalidArgumentException('The number of runs must be a whole number greater than 0.');
    }

    if (!is_string($directory) || !is_dir($directory)) {
      throw new \InvalidArgumentException('The directory for the dumps does not exist.');
    }

    $this->printDatabase($output);
    $results = [];

    // A different first dump in each run spreads the effect of a cold cache.
    for ($run = 0; $run < (int) $runs; $run++) {
      $names = array_keys(static::DUMPS);
      $offset = $run % count($names);

      foreach ([...array_slice($names, $offset), ...array_slice($names, 0, $offset)] as $name) {
        $result = $this->measure($name, $directory . '/benchmark-' . $name . '.sql');
        $results[$name][] = $result;
        $output->writeln(sprintf('Run %d, %s: %.1f s, CPU %.1f s, %.0f MB of memory, %.2f GB dump', $run + 1, $name, ...$result));
      }
    }

    $output->writeln(['', '| Dump | Time | Range | CPU time | Peak memory | Dump size |', '|---|---|---|---|---|---|']);

    foreach (static::DUMPS as $name => $title) {
      $times = array_column($results[$name], 0);
      $output->writeln(sprintf('| %s | %.0f s | %.0f-%.0f s | %.0f s | %.0f MB | %.1f GB |', $title, $this->getMedian($times), min($times), max($times), $this->getMedian(array_column($results[$name], 1)), $this->getMedian(array_column($results[$name], 2)), $this->getMedian(array_column($results[$name], 3))));
    }

    return Command::SUCCESS;
  }

  /**
   * Print the server version and the size of each table.
   */
  protected function printDatabase(OutputInterface $output): void {
    $connection = $this->connect();
    $output->writeln('Server: ' . $this->fetch($connection, 'SELECT VERSION() AS version')[0]['version']);
    $tables = $this->fetch($connection, 'SELECT TABLE_NAME AS name, DATA_LENGTH / 1e9 AS data, INDEX_LENGTH / 1e9 AS indexes FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY DATA_LENGTH DESC');

    foreach ($tables as $table) {
      $output->writeln(sprintf('%s: %.2f GB of data, %.2f GB of indexes', $table['name'], $table['data'], $table['indexes']));
    }

    $output->writeln(sprintf('Total: %.2f GB of data, %.2f GB of indexes', array_sum(array_column($tables, 'data')), array_sum(array_column($tables, 'indexes'))));
  }

  /**
   * Make a dump once.
   *
   * @return array{float, float, float, float}
   *   The time in seconds, the CPU time in seconds, the peak memory in
   *   megabytes and the size of the dump in gigabytes.
   */
  protected function measure(string $name, string $file): array {
    // The options give the same kind of dump as the defaults of "export db".
    $command = match ($name) {
      'mysqldump' => [
        'mysqldump',
        '--host=' . $this->getVariable('HOST'),
        '--port=' . $this->getVariable('PORT', '3306'),
        '--user=' . $this->getVariable('USER'),
        '--single-transaction',
        '--complete-insert',
        '--hex-blob',
        '--no-tablespaces',
        '--default-character-set=utf8mb4',
        '--result-file=' . $file,
        $this->getVariable('DATABASE'),
      ],
      'own-export' => [PHP_BINARY, __DIR__ . '/benchmark.php', 'export', $file],
      default => [PHP_BINARY, dirname(__DIR__, 2) . '/bin/sanitizer', 'export', 'db', '--config=' . __DIR__ . '/sanitizer.yml', '--profile=' . $name, $file],
    };

    $process = new Process(['/usr/bin/time', '--format=%e %U %S %M', ...$command], NULL, ['MYSQL_PWD' => $this->getVariable('PASSWORD')], NULL, NULL);

    try {
      $process->mustRun();
      clearstatcache();
      $size = (float) filesize($file);
    }
    finally {
      File::remove($file);
    }

    // The line of GNU time is the last one, after any warnings.
    $lines = explode("\n", trim($process->getErrorOutput()));
    [$time, $user_time, $system_time, $memory] = array_map(floatval(...), explode(' ', end($lines)));

    return [$time, $user_time + $system_time, $memory * 1024 / 1e6, $size / 1e9];
  }

  /**
   * Get the median of a list of numbers.
   *
   * @param array<float> $values
   *   The numbers.
   */
  protected function getMedian(array $values): float {
    sort($values);
    $middle = intdiv(count($values), 2);

    return count($values) % 2 === 1 ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
  }

}
