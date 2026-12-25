<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Traits;

/**
 * Creates databases and a read-only user on a real server.
 *
 * The SANITIZER_TEST_DB_* variables have the connection of a user that can
 * create databases and users. Without them, the tests are skipped.
 */
trait DatabaseTrait {

  /**
   * The connection of the user that prepares the databases.
   */
  protected \PDO $databaseAdmin;

  /**
   * The host of the server.
   */
  protected string $databaseHost;

  /**
   * The port of the server.
   */
  protected string $databasePort;

  /**
   * The name of the database to export.
   */
  protected string $databaseSource;

  /**
   * The name of the empty database to load a dump into.
   */
  protected string $databaseTarget;

  /**
   * The name of the user that can only read the source database.
   */
  protected string $databaseUser;

  /**
   * The password of the user that can only read.
   */
  protected string $databasePassword;

  /**
   * Create the databases and the user.
   */
  protected function databaseSetUp(): void {
    $host = getenv('SANITIZER_TEST_DB_HOST');

    if ($host === FALSE || $host === '') {
      $this->markTestSkipped('The SANITIZER_TEST_DB_HOST variable is not set.');
    }

    $this->databaseHost = $host;
    $this->databasePort = getenv('SANITIZER_TEST_DB_PORT') ?: '3306';
    $this->databaseAdmin = new \PDO(sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $this->databaseHost, $this->databasePort), getenv('SANITIZER_TEST_DB_USER') ?: 'root', getenv('SANITIZER_TEST_DB_PASSWORD') ?: '', [\PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]);

    $suffix = bin2hex(random_bytes(4));
    $this->databaseSource = 'sanitizer_source_' . $suffix;
    $this->databaseTarget = 'sanitizer_target_' . $suffix;
    $this->databaseUser = 'reader_' . $suffix;
    $this->databasePassword = 'Pass-' . bin2hex(random_bytes(8));

    foreach ([$this->databaseSource, $this->databaseTarget] as $name) {
      $this->databaseAdmin->exec(sprintf('CREATE DATABASE `%s` CHARACTER SET utf8mb4', $name));
    }

    $this->databaseAdmin->exec(sprintf("CREATE USER '%s'@'%%' IDENTIFIED BY '%s'", $this->databaseUser, $this->databasePassword));
    $this->databaseAdmin->exec(sprintf("GRANT SELECT, SHOW VIEW ON `%s`.* TO '%s'@'%%'", $this->databaseSource, $this->databaseUser));
  }

  /**
   * Remove the databases and the user.
   */
  protected function databaseTearDown(): void {
    if (!isset($this->databaseAdmin)) {
      return;
    }

    foreach ([$this->databaseSource, $this->databaseTarget] as $name) {
      $this->databaseAdmin->exec(sprintf('DROP DATABASE IF EXISTS `%s`', $name));
    }

    $this->databaseAdmin->exec(sprintf("DROP USER IF EXISTS '%s'@'%%'", $this->databaseUser));
  }

  /**
   * Run SQL statements in a database, and fail on an error in any of them.
   */
  protected function databaseExecute(string $database, string $sql): void {
    $this->databaseAdmin->exec(sprintf('USE `%s`', $database));
    $statement = $this->databaseAdmin->query($sql);
    $this->assertInstanceOf(\PDOStatement::class, $statement);

    // An error in a later statement is thrown only when its result is read.
    do {
      $has_result = $statement->nextRowset();
    } while ($has_result);
  }

  /**
   * Get the rows of a query, run in a database.
   */
  protected function databaseFetch(string $database, string $sql): array {
    $this->databaseAdmin->exec(sprintf('USE `%s`', $database));
    $statement = $this->databaseAdmin->query($sql);
    $this->assertInstanceOf(\PDOStatement::class, $statement);

    return $statement->fetchAll();
  }

}
