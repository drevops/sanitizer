<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database;

use AlexSkrypnyk\File\File;
use Pdo\Mysql;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;
use Symfony\Component\Process\Process;

/**
 * Gets the database connection of a Drupal site from the site's own Drush.
 *
 * The output of Drush can contain the password in any form, so no message has
 * any part of it.
 */
class DrushConnection {

  /**
   * Path to Drush from the root directory of a project.
   */
  protected const string DRUSH = 'vendor/bin/drush';

  /**
   * Drupal drivers that connect to MySQL or MariaDB.
   */
  protected const array DRIVERS = ['mysql', 'mysqli', 'mariadb'];

  /**
   * PDO options that encrypt the connection and verify the server.
   */
  protected const array TLS_OPTIONS = [
    Mysql::ATTR_SSL_KEY,
    Mysql::ATTR_SSL_CERT,
    Mysql::ATTR_SSL_CA,
    Mysql::ATTR_SSL_CAPATH,
    Mysql::ATTR_SSL_CIPHER,
    Mysql::ATTR_SSL_VERIFY_SERVER_CERT,
  ];

  /**
   * The number of seconds that Drush can run.
   */
  protected const int TIMEOUT = 60;

  /**
   * Get the connection.
   *
   * @param list<string> $directories
   *   The directories that can be the root of the project. The first one that
   *   has Drush is used. Parent directories are not searched, because other
   *   users of the machine can have write access to them.
   *
   * @return array<string, string|array<int, bool|int|string>>|null
   *   The connection, keyed by the names that Connection uses, or NULL when no
   *   directory has Drush.
   *
   * @throws \DrevOps\Sanitizer\Database\ExportException
   *   When Drush doesn't give a connection to a MySQL or MariaDB database.
   */
  public function find(array $directories): ?array {
    foreach ($directories as $directory) {
      if (File::exists($directory . '/' . static::DRUSH)) {
        return $this->parse($this->run($directory), $directory);
      }
    }

    return NULL;
  }

  /**
   * Run Drush in the root directory of a project.
   *
   * @return string
   *   The standard output, which contains the password.
   */
  protected function run(string $directory): string {
    $command = [
      // The launcher is a PHP or a shell script, depending on the version.
      $directory . '/' . static::DRUSH,
      'sql:conf',
      // Without this option, Drush runs the "mysql" client with the password as
      // an argument, which every user of the machine can see.
      '--all',
      '--show-passwords',
      '--format=json',
      '--no-interaction',
    ];
    $variables = [
      // Symfony Console exports its own verbosity in this variable. With the
      // "--quiet" option, Drush would print nothing.
      'SHELL_VERBOSITY' => FALSE,
      // Drush reads its current directory from this variable first.
      'PWD' => $directory,
    ];

    try {
      $process = new Process($command, $directory, $variables, NULL, static::TIMEOUT);
      $process->run();
    }
    catch (ProcessException) {
      throw $this->createException($directory, 'did not start or did not finish');
    }

    if (!$process->isSuccessful()) {
      throw $this->createException($directory, sprintf('failed with the exit code %d', $process->getExitCode()));
    }

    return $process->getOutput();
  }

  /**
   * Convert the output of Drush to a connection.
   *
   * @return array<string, string|array<int, bool|int|string>>
   *   The connection, keyed by the names that Connection uses.
   */
  protected function parse(string $output, string $directory): array {
    // PHP can print warnings to standard output before the connection.
    $start = strrpos("\n" . $output, "\n{");
    $databases = $start === FALSE ? NULL : json_decode(substr($output, $start), TRUE);
    $targets = is_array($databases) ? $databases['default'] ?? NULL : NULL;
    $values = is_array($targets) ? $targets['default'] ?? NULL : NULL;

    if (!is_array($values)) {
      throw $this->createException($directory, 'did not return a connection');
    }

    $pdo_options = is_array($values['pdo'] ?? NULL) ? $values['pdo'] : [];
    $tls_options = array_filter(array_intersect_key($pdo_options, array_flip(static::TLS_OPTIONS)), static fn(mixed $value): bool => is_bool($value) || is_int($value) || is_string($value));

    // An empty value is the same as a missing one.
    $values = array_map(strval(...), array_filter($values, static fn(mixed $value): bool => is_int($value) || (is_string($value) && $value !== '')));

    if (!in_array($values['driver'] ?? '', static::DRIVERS, TRUE)) {
      throw $this->createException($directory, 'did not return a connection to a MySQL or MariaDB database');
    }

    if (!isset($values['database'])) {
      throw $this->createException($directory, 'did not return a database name');
    }

    // Drupal ignores the host and the port when the connection has a socket.
    // PDO does the opposite: it ignores the socket when it gets another host.
    $keys = ['database' => 'name', 'username' => 'user', 'password' => 'password'];
    $keys += isset($values['unix_socket']) ? ['unix_socket' => 'unix_socket'] : ['host' => 'host', 'port' => 'port'];
    $connection = [];

    foreach ($keys as $key => $name) {
      if (isset($values[$key])) {
        $connection[$name] = $values[$key];
      }
    }

    if ($tls_options !== []) {
      $connection['driver_options'] = $tls_options;
    }

    return $connection;
  }

  /**
   * Create the exception for a failure of Drush.
   */
  protected function createException(string $directory, string $problem): ExportException {
    return new ExportException(sprintf('Drush %s, so the database connection is unknown. To see why, run "%s sql:conf" in "%s".', $problem, static::DRUSH, $directory));
  }

}
