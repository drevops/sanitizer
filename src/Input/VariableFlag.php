<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Input;

use DrevOps\Sanitizer\Config\ConfigException;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/**
 * Command option without a value that can also be set with a variable.
 *
 * The command line wins over the variable. The option also has a "--no-" form,
 * which switches off what the variable switches on.
 */
class VariableFlag extends InputOption {

  public function __construct(string $name, protected string $variable, string $description) {
    parent::__construct($name, NULL, InputOption::VALUE_NEGATABLE, sprintf('%s [variable: %s]', $description, $variable));
  }

  /**
   * Tell whether the option is on for a run.
   *
   * @throws \DrevOps\Sanitizer\Config\ConfigException
   *   When the variable is neither a yes nor a no.
   */
  public function resolve(InputInterface $input): bool {
    $value = $input->getOption($this->getName());

    if (is_bool($value)) {
      return $value;
    }

    // An empty variable is FALSE here, so it counts as not set.
    return filter_var((string) getenv($this->variable), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? throw new ConfigException(sprintf('The "%s" variable has to be "1" or "0".', $this->variable));
  }

}
