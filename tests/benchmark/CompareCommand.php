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
 * Measures 1 or 2 revisions with PHPBench and compares them.
 *
 * Both revisions are measured with the benchmarks and the PHPBench of this
 * checkout. They take turns, so a change in the speed of the machine affects
 * both. A benchmark that fails on the base is shown without a comparison.
 *
 * The copies made without Sanitizer don't depend on a revision. They are
 * measured once in each round, and never fail the comparison.
 */
class CompareCommand extends Command {

  /**
   * The group of benchmarks that measure a revision.
   */
  protected const string REVISION_GROUP = 'revision';

  /**
   * The group of benchmarks that copy the same data without Sanitizer.
   */
  protected const string REFERENCE_GROUP = 'reference';

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    $this->setName('compare');
    $this->setDescription('Compare the time and memory of 2 revisions');
    $this->addOption('head', NULL, InputOption::VALUE_REQUIRED, 'The directory of the changed revision, with its dependencies installed', dirname(__DIR__, 2));
    $this->addOption('base', NULL, InputOption::VALUE_REQUIRED, 'The directory of the revision to compare with. Without it, the head is only measured');
    $this->addOption('rounds', NULL, InputOption::VALUE_REQUIRED, 'How many times to measure each revision', '10');
    $this->addOption('filter', NULL, InputOption::VALUE_REQUIRED, 'Run only the benchmarks with this text in their class or method name');
    $this->addOption('output', NULL, InputOption::VALUE_REQUIRED, 'A file to also write the table to');
  }

  /**
   * {@inheritdoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output): int {
    $rounds = $input->getOption('rounds');

    if (!is_string($rounds) || !ctype_digit($rounds) || (int) $rounds < 1) {
      throw new \InvalidArgumentException('The number of rounds must be a whole number greater than 0.');
    }

    $filter = $input->getOption('filter');
    $filter = is_string($filter) ? $filter : NULL;
    $file = $input->getOption('output');
    $directories = ['head' => $this->getDirectory($input, 'head')];

    if ($input->getOption('base') !== NULL) {
      $directories = ['base' => $this->getDirectory($input, 'base')] + $directories;
    }

    $results = ['base' => new Results(), 'head' => new Results(), 'reference' => new Results()];
    $logs = dirname(__DIR__, 2) . '/.logs/benchmark';
    File::remove($logs);
    File::mkdir($logs);

    // The results of the first round are not used. It fills the caches of the
    // database server and the file system.
    for ($round = 0; $round <= (int) $rounds; $round++) {
      $output->writeln($round === 0 ? 'Warm-up' : sprintf('Round %d of %d', $round, $rounds));
      $order = $round % 2 === 0 ? $directories : array_reverse($directories);

      foreach ($order + ['reference' => $directories['head']] as $revision => $directory) {
        $group = $revision === 'reference' ? static::REFERENCE_GROUP : static::REVISION_GROUP;
        $result = $this->measure($directory, sprintf('%s/%s-%d.xml', $logs, $revision, $round), $group, $filter);

        if ($round > 0) {
          $results[$revision]->addFile($result);
        }
      }
    }

    $comparison = new Comparison($results['head'], isset($directories['base']) ? $results['base'] : NULL, $results['reference']);
    $regressions = $comparison->getRegressions();
    $failures = array_keys($results['head']->getErrors());
    $lines = [...$comparison->getTable(), ...$this->formatList('Failed', $failures), ...$this->formatList('Regressions', $regressions)];

    if (isset($directories['base']) && $regressions === [] && $failures === []) {
      $lines = [...$lines, '', 'No regression.'];
    }

    $reference_table = $comparison->getReferenceTable();

    if ($reference_table !== []) {
      $lines = [...$lines, '', '**Compared with a copy without Sanitizer.** Each time in a row is for the same rows or files:', '', ...$reference_table];
    }

    $output->writeln(['', ...$lines], OutputInterface::OUTPUT_RAW);

    if (is_string($file)) {
      File::dump($file, implode("\n", $lines) . "\n");
    }

    foreach ($results as $revision => $result) {
      foreach ($result->getErrors() as $name => $error) {
        $output->writeln(sprintf('Failed on the %s: %s: %s', $revision, $name, $error), OutputInterface::OUTPUT_RAW);
      }
    }

    if ($failures !== [] || $results['head']->getNames() === []) {
      throw new \RuntimeException('A benchmark failed on the head, or none was found.');
    }

    return $regressions === [] ? Command::SUCCESS : Command::FAILURE;
  }

  /**
   * Format a Markdown list with a title, or nothing for an empty list.
   *
   * @param string $title
   *   The title.
   * @param list<string> $items
   *   The items.
   *
   * @return list<string>
   *   The lines.
   */
  protected function formatList(string $title, array $items): array {
    return $items === [] ? [] : ['', '**' . $title . ':**', '', ...array_map(static fn(string $item): string => '- ' . $item, $items)];
  }

  /**
   * Get the absolute path of a revision from an option.
   */
  protected function getDirectory(InputInterface $input, string $option): string {
    $value = $input->getOption($option);
    $directory = is_string($value) ? realpath($value) : FALSE;

    if ($directory === FALSE || !is_file($directory . '/vendor/autoload.php')) {
      throw new \InvalidArgumentException(sprintf('The directory in "--%s" does not exist, or its dependencies are not installed.', $option));
    }

    return $directory;
  }

  /**
   * Run the benchmarks of a group once on a revision.
   *
   * @param string $directory
   *   The directory of the revision.
   * @param string $file
   *   Path to the XML file to write the results to.
   * @param string $group
   *   The group of the benchmarks.
   * @param string|null $filter
   *   Text in the names of the benchmarks to run, or NULL to run all.
   *
   * @return string
   *   The path to the XML file.
   */
  protected function measure(string $directory, string $file, string $group, ?string $filter): string {
    $root = dirname(__DIR__, 2);
    $command = [PHP_BINARY, $root . '/vendor/bin/phpbench', 'run', '--progress=none', '--working-dir=' . $root, '--bootstrap=' . $directory . '/vendor/autoload.php', '--dump-file=' . $file, '--group=' . $group];

    if ($filter !== NULL) {
      $command[] = '--filter=' . $filter;
    }

    $process = new Process($command, $root, NULL, NULL, NULL);
    $process->run();

    // PHPBench also fails when only 1 benchmark did. The file has its error.
    if (!is_file($file)) {
      throw new \RuntimeException('PHPBench failed: ' . $process->getOutput() . $process->getErrorOutput());
    }

    return $file;
  }

}
