<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Dump;

use DrevOps\Sanitizer\Database\ExportException;
use DrevOps\Sanitizer\Report\Report;
use Pdo\Mysql;

/**
 * A connection that sees 1 moment of the source database and can't change it.
 *
 * A read-only transaction with a consistent snapshot is open for as long as
 * the object exists. Only InnoDB tables have snapshots.
 */
class Connection {

  /**
   * Character set of the connection and of the dump.
   */
  public const string CHARACTER_SET = 'utf8mb4';

  /**
   * SQL mode of the connection and of the dump.
   *
   * The mode decides how values are quoted. If the 2 modes differ, a value can
   * end its quotes early and run as SQL when the dump is loaded.
   */
  public const string SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';

  /**
   * Time zone of the connection and of the dump, for "TIMESTAMP" values.
   */
  public const string TIME_ZONE = '+00:00';

  /**
   * Prepares the session and starts the transaction.
   *
   * The server ends a query that runs for too long, or that waits too long for
   * a slow output. MariaDB has another name for the first limit.
   */
  protected const array SESSION_STATEMENTS = [
    "SET SESSION sql_mode = '" . self::SQL_MODE . "', time_zone = '" . self::TIME_ZONE . "', sql_quote_show_create = 1",
    'SET SESSION net_write_timeout = 3600 /*!80000 , max_execution_time = 0 */ /*M!100100 , max_statement_time = 0 */',
    'SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ',
    'START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY',
  ];

  /**
   * PDO options that make the driver use TLS.
   */
  protected const array TLS_OPTIONS = [
    Mysql::ATTR_SSL_KEY,
    Mysql::ATTR_SSL_CERT,
    Mysql::ATTR_SSL_CA,
    Mysql::ATTR_SSL_CAPATH,
    Mysql::ATTR_SSL_CIPHER,
  ];

  /**
   * The driver connection.
   */
  protected \PDO $pdo;

  /**
   * Connect to a database.
   *
   * @param array<string, mixed> $values
   *   The connection: "name", "user", "password", "host", "port",
   *   "unix_socket" and "driver_options". Each one except "name" is optional.
   *
   * @throws \DrevOps\Sanitizer\Database\ExportException
   *   When the connection fails.
   */
  public function __construct(#[\SensitiveParameter] array $values) {
    $dsn = ['charset=' . static::CHARACTER_SET];

    foreach (['host' => 'host', 'port' => 'port', 'unix_socket' => 'unix_socket', 'name' => 'dbname'] as $key => $parameter) {
      $value = $this->getText($values, $key);

      if ($value !== '') {
        // In a DSN, 2 semicolons stand for 1 in the value.
        $dsn[] = $parameter . '=' . str_replace(';', ';;', $value);
      }
    }

    if ($this->getText($values, 'name') === '') {
      throw new ExportException('The database connection has no database name.');
    }

    $options = [
      \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
      // Without this, PHP converts a "FLOAT" or "DOUBLE" value and changes its
      // last digits.
      \PDO::ATTR_STRINGIFY_FETCHES => TRUE,
      // A buffered query holds the whole table in memory.
      Mysql::ATTR_USE_BUFFERED_QUERY => FALSE,
      Mysql::ATTR_MULTI_STATEMENTS => FALSE,
    ];

    // The driver reports a failed connection with a warning too.
    set_error_handler(static fn(): bool => TRUE);

    try {
      $this->pdo = new \PDO('mysql:' . implode(';', $dsn), $this->getText($values, 'user'), $this->getText($values, 'password'), $options + (array) ($values['driver_options'] ?? []));

      foreach (static::SESSION_STATEMENTS as $statement) {
        $this->pdo->exec($statement);
      }
    }
    catch (\PDOException $exception) {
      throw new ExportException(Report::escapeControls($exception->getMessage()), 0, $exception);
    }
    finally {
      restore_error_handler();
    }
  }

  /**
   * Tell whether a connection goes over a network without TLS.
   *
   * A name other than "localhost" counts as another machine, whatever its
   * address is.
   *
   * @param array<string, mixed> $values
   *   The connection, as the constructor takes it.
   */
  public static function isExposed(#[\SensitiveParameter] array $values): bool {
    $host = $values['host'] ?? '';
    // The driver accepts a port after the host, such as "[::1]:3306".
    $host = is_string($host) ? preg_replace('/^(\[[^\]]*\]|[^:]*):\d+$/D', '$1', $host) : '';

    if (isset($values['unix_socket']) || $host === NULL || $host === '' || strtolower($host) === 'localhost') {
      return FALSE;
    }

    if (array_intersect_key((array) ($values['driver_options'] ?? []), array_flip(static::TLS_OPTIONS)) !== []) {
      return FALSE;
    }

    $address = (string) @inet_pton(trim($host, '[]'));

    // An IPv6 address can have an IPv4 address in its last 4 bytes.
    if (strlen($address) === 16 && str_starts_with($address, str_repeat("\0", 10) . "\xFF\xFF")) {
      $address = substr($address, 12);
    }

    $is_loopback = strlen($address) === 4 ? $address[0] === "\x7F" : $address === inet_pton('::1');

    return !$is_loopback;
  }

  /**
   * Run a statement that returns no rows.
   */
  public function execute(string $sql): void {
    $this->pdo->exec($sql);
  }

  /**
   * Get all rows of a query.
   *
   * @return list<array<string, string|null>>
   *   The rows, keyed by column.
   *
   * @throws \DrevOps\Sanitizer\Database\ExportException
   *   When the query fails.
   */
  public function fetchAll(string $sql): array {
    try {
      /** @var list<array<string, string|null>> $rows */
      $rows = $this->query($sql, \PDO::FETCH_ASSOC)->fetchAll();
    }
    catch (\PDOException $exception) {
      throw new ExportException(Report::escapeControls($exception->getMessage()), 0, $exception);
    }

    return $rows;
  }

  /**
   * Start a query whose rows stay on the server until they are read.
   *
   * @return \PDOStatement
   *   The statement. Each of its rows is a list of values.
   */
  public function stream(string $sql): \PDOStatement {
    return $this->query($sql, \PDO::FETCH_NUM);
  }

  /**
   * Let the server parse a statement, without running it.
   *
   * @return string|null
   *   What is wrong, or NULL. It has only the number of the server's error,
   *   because the message of the server can quote a part of the statement.
   *
   * @throws \DrevOps\Sanitizer\Database\ExportException
   *   When the connection fails.
   */
  public function findError(string $sql): ?string {
    try {
      // The prepared statements of the driver replace ":name" in the text.
      $this->pdo->exec('PREPARE statement FROM ' . $this->pdo->quote($sql));
      $this->pdo->exec('DEALLOCATE PREPARE statement');
    }
    catch (\PDOException $exception) {
      $code = $exception->errorInfo[1] ?? 0;

      // The codes from 2000 to 2999 are errors of the client.
      if ($code < 1000 || ($code >= 2000 && $code < 3000)) {
        throw new ExportException(Report::escapeControls($exception->getMessage()), 0, $exception);
      }

      $reason = match ($code) {
        1054 => 'it uses a column that does not exist',
        1064 => 'it has a syntax error',
        1146 => 'it uses a table that does not exist',
        default => 'the server refuses it',
      };

      return sprintf('%s (server error %d).', $reason, $code);
    }

    return NULL;
  }

  /**
   * Get the function that quotes a value for the SQL mode and character set.
   *
   * @return \Closure(string): (string|false)
   *   The function of the driver.
   */
  public function getQuote(): \Closure {
    return $this->pdo->quote(...);
  }

  /**
   * Run a query.
   */
  protected function query(string $sql, int $fetch_mode): \PDOStatement {
    return $this->pdo->query($sql, $fetch_mode) ?: throw new \LogicException('The driver does not throw its errors.');
  }

  /**
   * Get a value of the connection as text.
   *
   * @param array<string, mixed> $values
   *   The connection.
   * @param string $key
   *   The key of the value.
   */
  protected function getText(#[\SensitiveParameter] array $values, string $key): string {
    $value = $values[$key] ?? '';

    return is_scalar($value) ? (string) $value : '';
  }

}
