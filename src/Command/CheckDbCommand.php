<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Command;

use DrevOps\Sanitizer\Config\Profile;
use DrevOps\Sanitizer\Database\DatabaseExporter;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Checks the database rules of a profile, without writing a dump.
 */
class CheckDbCommand extends DatabaseCommand {

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    parent::configure();

    $this->setName('check db');
    $this->setDescription('Check the rules against the database');
  }

  /**
   * {@inheritdoc}
   */
  protected function executeRules(Profile $profile, array $connection, InputInterface $input, OutputInterface $output): void {
    $report = (new DatabaseExporter())->check($profile->getGdprDump(), $profile->directory, $connection, $profile->preset, $this->getList($this->structureTablesOption, $input, 'table name'), $this->getList($this->excludeTablesOption, $input, 'table name'));

    $output->writeln('The rules are valid.');
    $output->writeln(array_map(OutputFormatter::escape(...), $report->getLines()));
  }

}
