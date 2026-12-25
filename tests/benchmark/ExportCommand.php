<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Benchmark;

use DrevOps\Sanitizer\Database\Dump\Connection;
use DrevOps\Sanitizer\Database\Dump\Dumper;
use DrevOps\Sanitizer\Database\Dump\Plan;
use DrevOps\Sanitizer\Database\Dump\Schema;
use DrevOps\Sanitizer\Database\DumpTarget;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Copies the database with the app's own streaming export.
 */
class ExportCommand extends Command {

  use ConnectionTrait;

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    $this->setName('export');
    $this->setDescription('Copy the database with the streaming export');
    $this->addArgument('file', InputArgument::REQUIRED, 'The file to write');
  }

  /**
   * {@inheritdoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output): int {
    $file = $input->getArgument('file');

    if (!is_string($file)) {
      throw new \InvalidArgumentException('The file must be a path.');
    }

    $connection = new Connection([
      'host' => $this->getVariable('HOST'),
      'port' => $this->getVariable('PORT', '3306'),
      'user' => $this->getVariable('USER'),
      'password' => $this->getVariable('PASSWORD'),
      'name' => $this->getVariable('DATABASE'),
    ]);
    (new Dumper($connection))->dump(new Plan(Schema::read($connection)), new DumpTarget($file));

    return Command::SUCCESS;
  }

}
