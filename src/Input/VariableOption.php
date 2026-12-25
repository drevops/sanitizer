<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Input;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/**
 * Command option that can also be set with an environment variable.
 *
 * The option takes 1 text value. The command line wins over the variable.
 */
class VariableOption extends InputOption {

  public function __construct(string $name, protected string $variable, string $description) {
    parent::__construct($name, NULL, InputOption::VALUE_REQUIRED, sprintf('%s [variable: %s]', $description, $variable));
  }

  /**
   * Get the value for a run.
   *
   * @return string|null
   *   The value from the command line, or else from the variable. NULL when
   *   neither is set. An empty variable counts as not set. An empty value from
   *   the command line is returned as it is.
   */
  public function resolve(InputInterface $input): ?string {
    $value = $input->getOption($this->getName());

    if (is_string($value)) {
      return $value;
    }

    $value = getenv($this->variable);

    return $value === FALSE || $value === '' ? NULL : $value;
  }

}
