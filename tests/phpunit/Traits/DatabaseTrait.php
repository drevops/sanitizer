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
   * The names of the databases to remove after the test.
   *
   * @var list<string>
   */
  protected array $databaseNames = [];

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

    $this->databaseUser = 'reader_' . bin2hex(random_bytes(4));
    $this->databasePassword = 'Pass-' . bin2hex(random_bytes(8));
    $this->databaseAdmin->exec(sprintf("CREATE USER '%s'@'%%' IDENTIFIED BY '%s'", $this->databaseUser, $this->databasePassword));

    $this->databaseSource = $this->databaseCreateReadable();
    $this->databaseTarget = $this->databaseCreate();
  }

  /**
   * Create an empty database, which is removed after the test.
   */
  protected function databaseCreate(): string {
    $name = 'sanitizer_test_' . bin2hex(random_bytes(4));
    $this->databaseNames[] = $name;
    $this->databaseAdmin->exec(sprintf('CREATE DATABASE `%s` CHARACTER SET utf8mb4', $name));

    return $name;
  }

  /**
   * Create an empty database that the user can only read.
   */
  protected function databaseCreateReadable(): string {
    $name = $this->databaseCreate();
    $this->databaseAdmin->exec(sprintf("GRANT SELECT, SHOW VIEW ON `%s`.* TO '%s'@'%%'", $name, $this->databaseUser));

    return $name;
  }

  /**
   * Remove the databases and the user.
   */
  protected function databaseTearDown(): void {
    if (!isset($this->databaseAdmin)) {
      return;
    }

    foreach ($this->databaseNames as $name) {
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
   * Load a dump into a database.
   *
   * "DELIMITER" is a command of the "mysql" client, and the server refuses it.
   * Like the client, this sends what is between 2 of them as 1 statement.
   */
  protected function databaseLoad(string $database, string $dump): void {
    $parts = preg_split('/^DELIMITER ;;\n(.*?);;\nDELIMITER ;$/ms', $dump, -1, PREG_SPLIT_DELIM_CAPTURE);
    $this->assertIsArray($parts);

    foreach ($parts as $part) {
      $this->databaseExecute($database, $part);
    }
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
