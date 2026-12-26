<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Command;

use DrevOps\Sanitizer\Config\Profile;
use DrevOps\Sanitizer\Files\FilesException;
use DrevOps\Sanitizer\Files\FilesMap;
use DrevOps\Sanitizer\Files\FileWalker;
use DrevOps\Sanitizer\Input\VariableOption;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Base class for a command that uses the files rules of a profile.
 *
 * Checks every rule before it reads the source. A source that can't be read
 * ends the run with the exit code Command::FAILURE.
 */
abstract class FilesCommand extends ProfileCommand {

  /**
   * Sets the paths to leave out.
   */
  protected VariableOption $excludeOption;

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    parent::configure();

    $this->excludeOption = new VariableOption('exclude', 'SANITIZER_FILES_EXCLUDE', 'More paths to leave out, comma separated, "*" and "**" allowed');

    $this->getDefinition()->addArgument(new InputArgument('source', InputArgument::REQUIRED, 'The files directory'));
    $this->getDefinition()->addOption($this->excludeOption);
  }

  /**
   * {@inheritdoc}
   */
  protected function executeProfile(Profile $profile, InputInterface $input, OutputInterface $output): int {
    $map = FilesMap::create($profile, $this->getList($this->excludeOption, $input, 'path'));
    $source = $input->getArgument('source');

    try {
      $this->executeMap($map, new FileWalker(is_string($source) ? $source : ''), $input, $output);
    }
    catch (FilesException $exception) {
      $this->writeError($output, $exception->getMessage());

      return Command::FAILURE;
    }

    return Command::SUCCESS;
  }

  /**
   * Run the command with the files rules of a profile.
   *
   * @throws \DrevOps\Sanitizer\Config\ConfigException
   *   When the input is wrong.
   * @throws \DrevOps\Sanitizer\Files\FilesException
   *   When the files can't be read or written.
   */
  abstract protected function executeMap(FilesMap $map, FileWalker $walker, InputInterface $input, OutputInterface $output): void;

}
