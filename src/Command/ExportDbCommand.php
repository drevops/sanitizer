<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Command;

use DrevOps\Sanitizer\Config\ConfigException;
use DrevOps\Sanitizer\Config\Profile;
use DrevOps\Sanitizer\Database\DatabaseExporter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Writes a sanitized database dump to a file or to standard output.
 */
class ExportDbCommand extends DatabaseCommand {

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    parent::configure();

    $this->setName('export db');
    $this->setDescription('Write a sanitized database dump');
    $this->addArgument('file', InputArgument::OPTIONAL, 'The file to write. Default: standard output');
  }

  /**
   * {@inheritdoc}
   */
  protected function executeRules(Profile $profile, array $connection, InputInterface $input, OutputInterface $output): void {
    $file = $input->getArgument('file') ?? 'php://stdout';

    if (!is_string($file) || $file === '') {
      throw new ConfigException('The path to the dump file is empty.');
    }

    if ($input->getArgument('file') !== NULL && str_contains($file, '://')) {
      throw new ConfigException(sprintf('The dump file "%s" is a URL, not a path.', $file));
    }

    $report = (new DatabaseExporter())->export($profile->getGdprDump(), $profile->directory, $connection, $file, $profile->preset, $this->getList($this->structureTablesOption, $input, 'table name'), $this->getList($this->excludeTablesOption, $input, 'table name'));
    $this->writeReport($output, $report);
  }

}
