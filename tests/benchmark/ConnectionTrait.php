<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Benchmark;

/**
 * Connects to the database that the variables of "export db" set.
 */
trait ConnectionTrait {

  /**
   * Get the value of a connection variable.
   */
  protected function getVariable(string $name, string $default = ''): string {
    $value = getenv('SANITIZER_DB_' . $name);

    return $value === FALSE || $value === '' ? $default : $value;
  }

  /**
   * Connect to the server.
   *
   * @param string|null $database
   *   The name of the database, or an empty string for none. Default: the one
   *   that the variable sets.
   */
  protected function connect(?string $database = NULL): \PDO {
    $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $this->getVariable('HOST'), $this->getVariable('PORT', '3306'), $database ?? $this->getVariable('DATABASE'));

    return new \PDO($dsn, $this->getVariable('USER'), $this->getVariable('PASSWORD'), [\PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC]);
  }

  /**
   * Get the rows of a query.
   *
   * @return list<array<string, scalar|null>>
   *   The rows, keyed by column.
   */
  protected function fetch(\PDO $connection, string $sql): array {
    $statement = $connection->query($sql);

    if (!$statement instanceof \PDOStatement) {
      throw new \RuntimeException('The query failed: ' . $sql);
    }

    /** @var list<array<string, scalar|null>> $rows */
    $rows = $statement->fetchAll();

    return $rows;
  }

}
