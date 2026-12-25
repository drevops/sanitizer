<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Command;

use DrevOps\Sanitizer\Config\ConfigException;
use DrevOps\Sanitizer\Config\Profile;
use DrevOps\Sanitizer\Database\DatabaseExporter;
use DrevOps\Sanitizer\Database\ExportException;
use DrevOps\Sanitizer\Input\VariableOption;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Writes a sanitized database dump to a file or to standard output.
 */
class ExportDbCommand extends ProfileCommand {

  /**
   * The variable that has the database password.
   *
   * There is no option for it, because other users of the machine can see the
   * arguments of a running command.
   */
  protected const string PASSWORD_VARIABLE = 'SANITIZER_DB_PASSWORD';

  /**
   * Options that set the connection, keyed by their gdpr-dump names.
   *
   * @var array<string, \DrevOps\Sanitizer\Input\VariableOption>
   */
  protected array $connectionOptions;

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    parent::configure();

    $this->setName('export db');
    $this->setDescription('Write a sanitized database dump');
    $this->setHelp(sprintf('The connection comes from the options, then the variables, then "database" in the gdpr-dump configuration. When none of them sets any part of it, it comes from the Drush of the project. The password has no option: set the "%s" variable.', static::PASSWORD_VARIABLE));
    $this->addArgument('file', InputArgument::OPTIONAL, 'The file to write. Default: standard output');

    $this->connectionOptions = [
      'host' => new VariableOption('host', 'SANITIZER_DB_HOST', 'The database host'),
      'port' => new VariableOption('port', 'SANITIZER_DB_PORT', 'The database port'),
      'user' => new VariableOption('user', 'SANITIZER_DB_USER', 'The database user'),
      'name' => new VariableOption('database', 'SANITIZER_DB_DATABASE', 'The database name'),
    ];

    $this->getDefinition()->addOptions($this->connectionOptions);
  }

  /**
   * {@inheritdoc}
   */
  protected function executeProfile(Profile $profile, InputInterface $input, OutputInterface $output): int {
    $file = $input->getArgument('file') ?? 'php://stdout';

    if (!is_string($file) || $file === '') {
      throw new ConfigException('The path to the dump file is empty.');
    }

    if ($input->getArgument('file') !== NULL && str_contains($file, '://')) {
      throw new ConfigException(sprintf('The dump file "%s" is a URL, not a path.', $file));
    }

    $rules = $profile->getGdprDump();

    // Without the rules of the preset, the dump would have real data.
    if ($profile->preset !== NULL) {
      throw new ConfigException(sprintf('The preset "%s" of the profile "%s" is not built yet, so "export db" cannot use it.', $profile->preset, $profile->name));
    }

    try {
      (new DatabaseExporter())->export($rules, $profile->directory, $this->getConnection($input), $file);
    }
    catch (ExportException $exception) {
      $this->writeError($output, $exception->getMessage());

      return Command::FAILURE;
    }

    return Command::SUCCESS;
  }

  /**
   * Get the connection values that are set outside the configuration file.
   *
   * @return array<string, string>
   *   The values, keyed by their gdpr-dump names.
   */
  protected function getConnection(InputInterface $input): array {
    $connection = [];

    foreach ($this->connectionOptions as $key => $option) {
      $value = $option->resolve($input);

      if ($value === '') {
        throw new ConfigException(sprintf('The "--%s" option is empty.', $option->getName()));
      }

      if ($value !== NULL) {
        $connection[$key] = $value;
      }
    }

    // PDO ignores a port that isn't a number and connects to the default one.
    if (isset($connection['port']) && (!ctype_digit($connection['port']) || (int) $connection['port'] < 1 || (int) $connection['port'] > 65535)) {
      throw new ConfigException(sprintf('The database port "%s" is not a number from 1 to 65535.', $connection['port']));
    }

    $password = getenv(static::PASSWORD_VARIABLE);

    if ($password !== FALSE && $password !== '') {
      $connection['password'] = $password;
    }

    return $connection;
  }

}
