<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Command;

use AlexSkrypnyk\File\File;
use DrevOps\Sanitizer\Config\ConfigException;
use DrevOps\Sanitizer\Config\Profile;
use DrevOps\Sanitizer\Database\DatabaseExporter;
use DrevOps\Sanitizer\Database\ExportException;
use DrevOps\Sanitizer\Input\VariableOption;
use Pdo\Mysql;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Base class for a command that uses the database rules of a profile.
 *
 * A failed connection ends the run with the exit code Command::FAILURE.
 */
abstract class DatabaseCommand extends ProfileCommand {

  /**
   * The variable that has the database password.
   *
   * There is no option for it, because other users of the machine can see the
   * arguments of a running command.
   */
  protected const string PASSWORD_VARIABLE = 'SANITIZER_DB_PASSWORD';

  /**
   * Options that set the connection, keyed by the names that Connection uses.
   *
   * @var array<string, \DrevOps\Sanitizer\Input\VariableOption>
   */
  protected array $connectionOptions;

  /**
   * Sets the certificate that the server is checked with.
   */
  protected VariableOption $certificateOption;

  /**
   * Sets the tables to write without their data.
   */
  protected VariableOption $structureTablesOption;

  /**
   * Sets the tables to leave out.
   */
  protected VariableOption $excludeTablesOption;

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    parent::configure();

    $this->setHelp(sprintf('The connection comes from the options, then the variables. When none of them sets any part of it, it comes from the Drush of the project. The password has no option: set the "%s" variable.', static::PASSWORD_VARIABLE));

    $this->connectionOptions = [
      'host' => new VariableOption('host', 'SANITIZER_DB_HOST', 'The database host'),
      'port' => new VariableOption('port', 'SANITIZER_DB_PORT', 'The database port'),
      'user' => new VariableOption('user', 'SANITIZER_DB_USER', 'The database user'),
      'name' => new VariableOption('database', 'SANITIZER_DB_DATABASE', 'The database name'),
      'unix_socket' => new VariableOption('socket', 'SANITIZER_DB_SOCKET', 'The path of a Unix socket, in place of a host and a port'),
    ];

    $this->certificateOption = new VariableOption('ssl-ca', 'SANITIZER_DB_SSL_CA', 'The path of a CA certificate. The connection then uses TLS, and the certificate of the server is checked');

    $this->structureTablesOption = new VariableOption('structure-tables', 'SANITIZER_DB_STRUCTURE_TABLES', 'More tables to write without their data, comma separated, "*" allowed');
    $this->excludeTablesOption = new VariableOption('exclude-tables', 'SANITIZER_DB_EXCLUDE_TABLES', 'More tables to leave out completely, comma separated, "*" allowed');

    $this->getDefinition()->addOptions([...$this->connectionOptions, $this->certificateOption]);
    $this->getDefinition()->addOptions([$this->structureTablesOption, $this->excludeTablesOption]);
  }

  /**
   * {@inheritdoc}
   */
  protected function executeProfile(Profile $profile, InputInterface $input, OutputInterface $output): int {
    try {
      $this->executeRules($profile, $this->getConnection($input), $input, $output);
    }
    catch (ExportException $exception) {
      $this->writeError($output, $exception->getMessage());

      return Command::FAILURE;
    }

    return Command::SUCCESS;
  }

  /**
   * Run the command with the database rules of a profile.
   *
   * @param \DrevOps\Sanitizer\Config\Profile $profile
   *   The profile.
   * @param array<string, mixed> $connection
   *   The connection. Empty when no part of it is set.
   * @param \Symfony\Component\Console\Input\InputInterface $input
   *   The input.
   * @param \Symfony\Component\Console\Output\OutputInterface $output
   *   The output.
   *
   * @throws \DrevOps\Sanitizer\Config\ConfigException
   *   When the rules or the input are wrong.
   * @throws \DrevOps\Sanitizer\Database\ExportException
   *   When the connection or the export fails.
   */
  abstract protected function executeRules(Profile $profile, #[\SensitiveParameter] array $connection, InputInterface $input, OutputInterface $output): void;

  /**
   * Create the exporter, which prints its warnings to standard error.
   */
  protected function createExporter(OutputInterface $output): DatabaseExporter {
    return new DatabaseExporter(warn: fn(string $message) => $this->writeWarning($output, $message));
  }

  /**
   * Get the connection from the options and the variables.
   *
   * @return array<string, mixed>
   *   The values, keyed by the names that Connection uses.
   */
  protected function getConnection(InputInterface $input): array {
    $connection = [];

    foreach ($this->connectionOptions as $key => $option) {
      $value = $this->resolveNotEmpty($option, $input);

      if ($value !== NULL) {
        $connection[$key] = $value;
      }
    }

    // PDO ignores a port that isn't a number and connects to the default one.
    if (isset($connection['port']) && (!ctype_digit($connection['port']) || (int) $connection['port'] < 1 || (int) $connection['port'] > 65535)) {
      throw new ConfigException(sprintf('The database port "%s" is not a number from 1 to 65535.', $connection['port']));
    }

    // PDO ignores the socket when the host is a name or an address.
    if (isset($connection['unix_socket']) && (isset($connection['host']) || isset($connection['port']))) {
      throw new ConfigException('The database connection has both a socket and a host or port. Set only one of them.');
    }

    $certificate = $this->resolveNotEmpty($this->certificateOption, $input);

    if ($certificate !== NULL) {
      if (!File::exists($certificate)) {
        throw new ConfigException(sprintf('The CA certificate "%s" does not exist.', $certificate));
      }

      $connection['driver_options'] = [Mysql::ATTR_SSL_CA => $certificate, Mysql::ATTR_SSL_VERIFY_SERVER_CERT => TRUE];
    }

    $password = getenv(static::PASSWORD_VARIABLE);

    if ($password !== FALSE && $password !== '') {
      $connection['password'] = $password;
    }

    return $connection;
  }

}
