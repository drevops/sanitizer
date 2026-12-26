<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Benchmark;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Creates the databases and the files that the PHPBench benchmarks read.
 */
class PrepareCommand extends Command {

  use ConnectionTrait;

  /**
   * How long the server can take to write its changes to the disk, in seconds.
   */
  protected const int FLUSH_TIMEOUT = 300;

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    $this->setName('prepare');
    $this->setDescription('Create the databases and the files for "compare" and "composer benchmark"');
    $this->addOption('scale', NULL, InputOption::VALUE_REQUIRED, 'Multiply the size of each database and the number of files, such as 0.1 for a quick trial', '1');
  }

  /**
   * {@inheritdoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output): int {
    $scale = $input->getOption('scale');

    if (!is_numeric($scale) || (float) $scale <= 0) {
      throw new \InvalidArgumentException('The scale must be a number greater than 0.');
    }

    $server = $this->connect('');

    foreach (DatabaseBench::SIZES as $name => $size) {
      $database = $this->getVariable('DATABASE', DatabaseBench::DEFAULT_PREFIX) . '_' . $name;
      $output->writeln(sprintf('Database %s', $database));
      $server->exec(sprintf('CREATE DATABASE IF NOT EXISTS `%s` CHARACTER SET utf8mb4', $database));
      (new FillCommand())->fill($this->connect($database), $size * (float) $scale, $output);
    }

    $this->flush($server);

    foreach (FilesBench::COUNTS as $count) {
      $directory = FilesBench::getDirectory() . '/' . $count;
      $output->writeln(sprintf('Directory %s', $directory));
      (new FileFiller())->fill($directory, max(1, (int) round($count * (float) $scale)));
    }

    return Command::SUCCESS;
  }

  /**
   * Wait until the server has written all data to the disk.
   *
   * It would otherwise do that during the first measurements.
   */
  protected function flush(\PDO $server): void {
    $limits = $this->fetch($server, 'SELECT @@GLOBAL.innodb_max_dirty_pages_pct AS high, @@GLOBAL.innodb_max_dirty_pages_pct_lwm AS low')[0];
    $server->exec('SET GLOBAL innodb_max_dirty_pages_pct = 0');

    try {
      for ($second = 0; (int) $this->fetch($server, "SHOW GLOBAL STATUS LIKE 'Innodb_buffer_pool_pages_dirty'")[0]['Value'] > 0; $second++) {
        if ($second === static::FLUSH_TIMEOUT) {
          throw new \RuntimeException(sprintf('The server did not write its data to the disk in %d seconds.', static::FLUSH_TIMEOUT));
        }

        sleep(1);
      }
    }
    finally {
      // The server lowers the second limit together with the first one.
      $server->exec('SET GLOBAL innodb_max_dirty_pages_pct = ' . (float) $limits['high']);
      $server->exec('SET GLOBAL innodb_max_dirty_pages_pct_lwm = ' . (float) $limits['low']);
    }
  }

}
