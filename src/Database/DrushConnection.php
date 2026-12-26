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
   * Path to Drupal's own launcher, which runs the commands of Drush 15.
   */
  protected const string DR = 'vendor/bin/dr';

  /**
   * A part of the message that the "drush" of Drush 15 fails with.
   */
  protected const string DR_NOTICE = 'call dr';

  /**
   * The arguments that make Drush 13 and 14 print all connections.
   *
   * Without "--all", Drush runs the "mysql" client with the password as an
   * argument, which every user of the machine can see.
   *
   * @var list<string>
   */
  protected const array DRUSH_ARGUMENTS = ['sql:conf', '--all', '--show-passwords', '--format=json', '--no-interaction'];

  /**
   * The arguments that make Drupal's launcher print the default connection.
   *
   * @var list<string>
   */
  protected const array DR_ARGUMENTS = ['sql:connect', '--format=json', '--no-interaction'];

  /**
   * The variable that selects a site by its directory in Drupal's launcher.
   */
  protected const string SITE_VARIABLE = 'DRUPAL_DEV_SITE_PATH';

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
   * PDO options that are not passed on, because the export doesn't need them.
   */
  protected const array IGNORED_OPTIONS = [
    Mysql::ATTR_USE_BUFFERED_QUERY,
    Mysql::ATTR_LOCAL_INFILE,
    Mysql::ATTR_COMPRESS,
    Mysql::ATTR_DIRECT_QUERY,
    Mysql::ATTR_FOUND_ROWS,
    Mysql::ATTR_IGNORE_SPACE,
    Mysql::ATTR_MULTI_STATEMENTS,
  ];

  /**
   * The first number of the PDO options that belong to a driver.
   */
  protected const int FIRST_DRIVER_OPTION = 1000;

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
        return $this->parse($this->read($directory), $directory);
      }
    }

    return NULL;
  }

  /**
   * Read the values of the default connection.
   *
   * @return mixed
   *   The values as the site has them, or NULL when there are none.
   */
  protected function read(string $directory): mixed {
    $drush = $this->run($directory, static::DRUSH, static::DRUSH_ARGUMENTS);

    if ($drush->isSuccessful()) {
      $databases = $this->decode($drush->getOutput());
      $targets = is_array($databases) ? $databases['default'] ?? NULL : NULL;

      return is_array($targets) ? $targets['default'] ?? NULL : NULL;
    }

    // Drush 14 has commands for Drupal's launcher too. After another failure,
    // that launcher could return the connection of another site.
    if (str_contains($drush->getErrorOutput(), static::DR_NOTICE) && File::exists($directory . '/' . static::DR)) {
      $dr = $this->run($directory, static::DR, static::DR_ARGUMENTS);

      if ($dr->isSuccessful()) {
        $this->checkSite($directory);

        return $this->decode($dr->getOutput());
      }
    }

    throw $this->createException($directory, sprintf('failed with the exit code %d', $drush->getExitCode()));
  }

  /**
   * Run a launcher in the root directory of a project.
   *
   * @param string $directory
   *   The root directory.
   * @param string $launcher
   *   Path to the launcher from the root directory.
   * @param list<string> $arguments
   *   The arguments.
   *
   * @return \Symfony\Component\Process\Process
   *   The finished process. Its output contains the password.
   */
  protected function run(string $directory, string $launcher, array $arguments): Process {
    $variables = [
      // Symfony Console exports its own verbosity in this variable. With the
      // "--quiet" option, Drush would print nothing.
      'SHELL_VERBOSITY' => FALSE,
      // Drush reads its current directory from this variable first.
      'PWD' => $directory,
    ];

    try {
      // The launcher is a PHP or a shell script, depending on the version.
      $process = new Process([$directory . '/' . $launcher, ...$arguments], $directory, $variables, NULL, static::TIMEOUT);
      $process->run();
    }
    catch (ProcessException) {
      throw $this->createException($directory, 'did not start or did not finish');
    }

    return $process;
  }

  /**
   * Check that Drupal's launcher returned the connection of the selected site.
   *
   * The launcher selects a site only by its directory. With an address, it
   * returns the connection of the default site and no error.
   */
  protected function checkSite(string $directory): void {
    $has_address = (string) getenv('DRUSH_OPTIONS_URI') !== '' || (string) getenv('DRUPAL_URI') !== '';

    if (!$has_address || (string) getenv(static::SITE_VARIABLE) !== '') {
      return;
    }

    // Drupal has more than 1 site only with this file. The web root is the
    // project directory or a directory in it.
    foreach (['', '/*'] as $web_root) {
      if (glob(addcslashes($directory, '*?[]{}\\') . $web_root . '/sites/sites.php')) {
        throw new ExportException(sprintf('Drush 15 cannot select a site of a multisite by its address, so the database connection is unknown. Set the "%s" variable to the directory of the site, such as "sites/example.com".', static::SITE_VARIABLE));
      }
    }
  }

  /**
   * Decode the JSON at the end of an output.
   */
  protected function decode(string $output): mixed {
    // PHP can print warnings to standard output before the connection.
    $start = strrpos("\n" . $output, "\n{");

    return $start === FALSE ? NULL : json_decode(substr($output, $start), TRUE);
  }

  /**
   * Convert the values of a site to a connection.
   *
   * @return array<string, string|array<int, bool|int|string>>
   *   The connection, keyed by the names that Connection uses.
   */
  protected function parse(mixed $values, string $directory): array {
    if (!is_array($values)) {
      throw $this->createException($directory, 'did not return a connection');
    }

    $tls_options = $this->parseTlsOptions(is_array($values['pdo'] ?? NULL) ? $values['pdo'] : []);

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
   * Get the TLS options, and refuse options that can't be told apart.
   *
   * The options have only numbers. A PHP that is built with another MySQL
   * library uses other numbers for them, and a lost TLS option would leave the
   * connection without protection.
   *
   * @param array<array-key, mixed> $options
   *   The PDO options of the site.
   *
   * @return array<int, bool|int|string>
   *   The TLS options.
   */
  protected function parseTlsOptions(array $options): array {
    $tls_options = [];

    foreach ($options as $key => $value) {
      if ($value === NULL || !is_int($key) || $key < static::FIRST_DRIVER_OPTION || $key === Mysql::ATTR_INIT_COMMAND) {
        continue;
      }

      $is_flag = is_bool($value) || is_int($value);

      if ($is_flag && in_array($key, static::IGNORED_OPTIONS, TRUE)) {
        continue;
      }

      // Every other TLS option is a path or a list of ciphers.
      $is_known = in_array($key, static::TLS_OPTIONS, TRUE) && $is_flag === ($key === Mysql::ATTR_SSL_VERIFY_SERVER_CERT);

      if (!$is_known || (!is_bool($value) && !is_int($value) && !is_string($value))) {
        throw new ExportException(sprintf('The database connection of the site has the PDO option %d, which cannot be read. It can be a TLS option of another build of PHP. Set the connection with options or variables, and the CA certificate with "--ssl-ca".', $key));
      }

      $tls_options[$key] = $value;
    }

    return $tls_options;
  }

  /**
   * Create the exception for a failure of Drush.
   */
  protected function createException(string $directory, string $problem): ExportException {
    // Without "--all", the "mysql" client can show the password to every user.
    $command = sprintf('"%s sql:conf --all"', static::DRUSH);

    if (File::exists($directory . '/' . static::DR)) {
      $command .= sprintf(', or "%s sql:connect --format=json" for Drush 15,', static::DR);
    }

    return new ExportException(sprintf('Drush %s, so the database connection is unknown. To see why, run %s in "%s".', $problem, $command, $directory));
  }

}
