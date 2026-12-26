<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Command;

use DrevOps\Sanitizer\Config\ConfigException;
use DrevOps\Sanitizer\Config\Profile;
use DrevOps\Sanitizer\Config\ProfileLoader;
use DrevOps\Sanitizer\Input\VariableOption;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Base class for a command that uses the rules of 1 profile.
 *
 * A wrong configuration ends the run with the exit code Command::INVALID.
 */
abstract class ProfileCommand extends Command {

  use ErrorOutputTrait;

  /**
   * The configuration file that is used when a run doesn't name one.
   */
  protected const string DEFAULT_CONFIG = 'sanitizer.yml';

  /**
   * Sets the configuration file.
   */
  protected VariableOption $configOption;

  /**
   * Sets the profile.
   */
  protected VariableOption $profileOption;

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    $this->configOption = new VariableOption('config', 'SANITIZER_CONFIG', sprintf('The configuration file. Default: %s in the current directory', static::DEFAULT_CONFIG));
    $this->profileOption = new VariableOption('profile', 'SANITIZER_PROFILE', 'The profile to use. Default: "sanitizer.profile" in the configuration file');

    $this->getDefinition()->addOptions([$this->configOption, $this->profileOption]);
  }

  /**
   * {@inheritdoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output): int {
    try {
      $profile = (new ProfileLoader())->load($this->configOption->resolve($input) ?? static::DEFAULT_CONFIG, $this->profileOption->resolve($input));

      return $this->executeProfile($profile, $input, $output);
    }
    catch (ConfigException $exception) {
      $this->writeError($output, $exception->getMessage());

      return Command::INVALID;
    }
  }

  /**
   * Run the command with the rules of a profile.
   *
   * @return int
   *   The exit code.
   *
   * @throws \DrevOps\Sanitizer\Config\ConfigException
   *   When the profile doesn't have what the command needs.
   */
  abstract protected function executeProfile(Profile $profile, InputInterface $input, OutputInterface $output): int;

  /**
   * Get the items of a comma-separated option.
   *
   * @param \DrevOps\Sanitizer\Input\VariableOption $option
   *   The option.
   * @param \Symfony\Component\Console\Input\InputInterface $input
   *   The input.
   * @param string $item
   *   What 1 item is, for the error message.
   *
   * @return list<string>
   *   The items. Empty when the option is not set.
   */
  protected function getList(VariableOption $option, InputInterface $input, string $item): array {
    $value = $this->resolveNotEmpty($option, $input);

    if ($value === NULL) {
      return [];
    }

    $items = array_map(trim(...), explode(',', $value));

    if (in_array('', $items, TRUE)) {
      throw new ConfigException(sprintf('The "--%s" option has an empty %s.', $option->getName(), $item));
    }

    return $items;
  }

  /**
   * Get the value of an option, and refuse an empty one.
   */
  protected function resolveNotEmpty(VariableOption $option, InputInterface $input): ?string {
    $value = $option->resolve($input);

    if ($value === '') {
      throw new ConfigException(sprintf('The "--%s" option is empty.', $option->getName()));
    }

    return $value;
  }

}
