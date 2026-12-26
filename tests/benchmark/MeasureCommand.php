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
 * Measures the time and the peak memory of each kind of copy.
 *
 * It compares "export db" with "mysqldump" and "export files" with "cp", and
 * prints 2 Markdown tables with the medians of all runs. It needs GNU time.
 */
class MeasureCommand extends Command {

  use ConnectionTrait;

  /**
   * The names of the measured dumps, keyed by the profile that makes them.
   *
   * "mysqldump" isn't a profile.
   */
  protected const array DUMPS = [
    'mysqldump' => '`mysqldump`',
    'no-rules' => '`export db` without rules',
    'replace' => '`export db` that copies every row and replaces data',
    'drupal' => '`export db` with the `drupal` preset, which empties some tables',
    'table-random' => '1 table, random emails',
    'table-faker' => '1 table, emails from Faker',
    'table-row-id' => '1 table, emails with the row ID',
  ];

  /**
   * The names of the measured copies, keyed by the profile that makes them.
   *
   * "cp" isn't a profile.
   */
  protected const array COPIES = [
    'cp' => '`cp -R`',
    'keep-all' => '`export files` that keeps every file',
    'replace-all' => '`export files` that replaces every file',
  ];

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    $this->setName('measure');
    $this->setDescription('Measure the time and memory of each kind of dump and copy of files');
    $this->addOption('runs', NULL, InputOption::VALUE_REQUIRED, 'How many times to make each dump and copy', '3');
    $this->addOption('files', NULL, InputOption::VALUE_REQUIRED, 'How many files to create and copy', '10000');
    $this->addOption('directory', NULL, InputOption::VALUE_REQUIRED, 'The directory to write to. Each dump and copy is removed after its run', '/dumps');
  }

  /**
   * {@inheritdoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output): int {
    $runs = $this->getNumber($input, 'runs');
    $files = $this->getNumber($input, 'files');
    $directory = $input->getOption('directory');

    if (!is_string($directory) || !is_dir($directory)) {
      throw new \InvalidArgumentException('The directory for the dumps does not exist.');
    }

    $this->printDatabase($output);
    $dumps = $this->measureAll(static::DUMPS, $runs, $output, fn(string $name): array => $this->measureDump($name, $directory . '/benchmark-' . $name . '.sql'));

    $source = $directory . '/benchmark-files';

    try {
      (new FileFiller())->fill($source, $files);
      $output->writeln(sprintf('Files: %s, %s', number_format($files), $this->formatSize($this->getSize($source))));
      $copies = $this->measureAll(static::COPIES, $runs, $output, fn(string $name): array => $this->measureCopy($name, $source, $directory . '/benchmark-copy'));
    }
    finally {
      File::remove($source);
    }

    $this->printTable($output, 'Dump', static::DUMPS, $dumps);
    $this->printTable($output, sprintf('Copy of %s files', number_format($files)), static::COPIES, $copies);

    return Command::SUCCESS;
  }

  /**
   * Get an option that has to be a whole number greater than 0.
   */
  protected function getNumber(InputInterface $input, string $option): int {
    $value = $input->getOption($option);

    if (!is_string($value) || !ctype_digit($value) || (int) $value < 1) {
      throw new \InvalidArgumentException(sprintf('The number of %s must be a whole number greater than 0.', $option));
    }

    return (int) $value;
  }

  /**
   * Measure each kind of dump or copy several times.
   *
   * @param array<string, string> $titles
   *   The titles, keyed by name.
   * @param int $runs
   *   How many times to measure each one.
   * @param \Symfony\Component\Console\Output\OutputInterface $output
   *   The output for the result of each run.
   * @param \Closure(string): array{float, float, float, float} $measure
   *   Measures 1 of them by its name.
   *
   * @return array<string, non-empty-list<array{float, float, float, float}>>
   *   The results of measure() for each run, keyed by name.
   */
  protected function measureAll(array $titles, int $runs, OutputInterface $output, \Closure $measure): array {
    $results = [];

    // A different first name in each run spreads the effect of a cold cache.
    for ($run = 0; $run < $runs; $run++) {
      $names = array_keys($titles);
      $offset = $run % count($names);

      foreach ([...array_slice($names, $offset), ...array_slice($names, 0, $offset)] as $name) {
        $result = $measure($name);
        $results[$name][] = $result;
        $output->writeln(sprintf('Run %d, %s: %.1f s, CPU %.1f s, %.0f MB of memory, %s written', $run + 1, $name, $result[0], $result[1], $result[2], $this->formatSize($result[3])));
      }
    }

    return $results;
  }

  /**
   * Print the medians as a Markdown table.
   *
   * @param \Symfony\Component\Console\Output\OutputInterface $output
   *   The output.
   * @param string $heading
   *   The heading of the first column.
   * @param array<string, string> $titles
   *   The titles of the rows, keyed by name.
   * @param array<string, non-empty-list<array{float, float, float, float}>> $results
   *   The results of measureAll().
   */
  protected function printTable(OutputInterface $output, string $heading, array $titles, array $results): void {
    $output->writeln(['', sprintf('| %s | Time | Range | CPU time | Peak memory | Size |', $heading), '|---|---|---|---|---|---|']);

    foreach ($titles as $name => $title) {
      $times = array_column($results[$name], 0);
      $output->writeln(sprintf('| %s | %.1f s | %.1f-%.1f s | %.1f s | %.0f MB | %s |', $title, $this->getMedian($times), min($times), max($times), $this->getMedian(array_column($results[$name], 1)), $this->getMedian(array_column($results[$name], 2)), $this->formatSize($this->getMedian(array_column($results[$name], 3)))));
    }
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
   *   The result of measure().
   */
  protected function measureDump(string $name, string $file): array {
    $command = $name === 'mysqldump' ? $this->createDumpCommand($this->getVariable('DATABASE'), $file) : $this->createExportCommand('db', 'sanitizer.yml', $name, [$file]);

    return $this->measure($command, $file);
  }

  /**
   * Copy the files once. The dummies are generated again in each run.
   *
   * @return array{float, float, float, float}
   *   The result of measure().
   */
  protected function measureCopy(string $name, string $source, string $target): array {
    $cache = $target . '-cache';

    try {
      return $this->measure($name === 'cp' ? ['cp', '-R', $source, $target] : $this->createExportCommand('files', 'files.yml', $name, ['--cache-dir=' . $cache, $source, $target]), $target);
    }
    finally {
      File::remove($cache);
    }
  }

  /**
   * Create the command of an export.
   *
   * @param string $type
   *   What to export: "db" or "files".
   * @param string $config
   *   The name of the configuration file.
   * @param string $profile
   *   The profile.
   * @param list<string> $arguments
   *   The other arguments.
   *
   * @return list<string>
   *   The program and its arguments.
   */
  protected function createExportCommand(string $type, string $config, string $profile, array $arguments): array {
    return [PHP_BINARY, dirname(__DIR__, 2) . '/bin/sanitizer', 'export', $type, '--config=' . __DIR__ . '/' . $config, '--profile=' . $profile, ...$arguments];
  }

  /**
   * Run a command once, and remove what it wrote.
   *
   * @param list<string> $command
   *   The program and its arguments.
   * @param string $target
   *   The file or directory that the command writes.
   *
   * @return array{float, float, float, float}
   *   The time in seconds, the CPU time in seconds, the peak memory in
   *   megabytes and the size of the target in bytes.
   */
  protected function measure(array $command, string $target): array {
    $process = new Process(['/usr/bin/time', '--format=%e %U %S %M', ...$command], NULL, ['MYSQL_PWD' => $this->getVariable('PASSWORD')], NULL, NULL);

    try {
      $process->mustRun();
      $size = $this->getSize($target);
    }
    finally {
      File::remove($target);
    }

    // The line of GNU time is the last one, after any warnings.
    $lines = explode("\n", trim($process->getErrorOutput()));
    [$time, $user_time, $system_time, $memory] = array_map(floatval(...), explode(' ', end($lines)));

    return [$time, $user_time + $system_time, $memory * 1024 / 1e6, $size];
  }

  /**
   * Get the size of a file, or of all files in a directory, in bytes.
   */
  protected function getSize(string $path): float {
    clearstatcache();

    if (!is_dir($path)) {
      return (float) filesize($path);
    }

    $size = 0.0;

    /** @var \SplFileInfo $file */
    foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS)) as $file) {
      $size += $file->getSize();
    }

    return $size;
  }

  /**
   * Format a number of bytes.
   */
  protected function formatSize(float $size): string {
    return $size < 1e9 ? sprintf('%.0f MB', $size / 1e6) : sprintf('%.1f GB', $size / 1e9);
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
