<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Placeholder for a command that isn't built yet.
 *
 * Accepts any arguments and options, and always fails.
 */
class UnbuiltCommand extends Command {

  use ErrorOutputTrait;

  public function __construct(string $name, string $description) {
    parent::__construct($name);

    $this->setDescription($description . ' (not built yet)');
    $this->ignoreValidationErrors();
  }

  /**
   * {@inheritdoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output): int {
    $this->writeError($output, sprintf('The "%s" command is not built yet.', $this->getName()));

    return Command::FAILURE;
  }

}
