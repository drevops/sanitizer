<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database;

use Druidfi\Mysqldump\TypeAdapter\TypeAdapterMysql;

/**
 * Corrects the parts of a dump that the parent class writes incorrectly.
 */
class TypeAdapter extends TypeAdapterMysql {

  /**
   * {@inheritdoc}
   *
   * Removes the definer from every view when the "skip_definer" setting is on.
   * The parent class leaves it in views that have "SQL SECURITY INVOKER".
   *
   * @param array<mixed> $row
   *   The result of the "SHOW CREATE VIEW" statement.
   */
  public function createView(array $row): string {
    if ($this->settings->skipDefiner() && is_string($row['Create View'] ?? NULL)) {
      $row['Create View'] = preg_replace('/^(CREATE(?:\s+ALGORITHM=\w+)?)\s+' . self::DEFINER_RE . '(\s+SQL SECURITY INVOKER\s+VIEW\s)/', '$1$2', $row['Create View']);
    }

    return parent::createView($row);
  }

  /**
   * {@inheritdoc}
   *
   * Keeps the SQL mode of the trigger, which decides how its statements run.
   *
   * @param array<mixed> $row
   *   The result of the "SHOW CREATE TRIGGER" statement.
   */
  public function createTrigger(array $row): string {
    $trigger = parent::createTrigger($row);

    if (!is_string($row['sql_mode'] ?? NULL)) {
      return $trigger;
    }

    return sprintf("SET @saved_sql_mode = @@sql_mode;\nSET sql_mode = '%s';\n%sSET sql_mode = @saved_sql_mode;\n\n", $row['sql_mode'], $trigger);
  }

  /**
   * {@inheritdoc}
   *
   * @param array<mixed> $colType
   *   A row of the "SHOW COLUMNS" statement.
   *
   * @return array<string, mixed>
   *   The type of the column and how its values are written.
   */
  public function parseColumnType(array $colType): array {
    $info = parent::parseColumnType($colType);

    // The query for a "bit" column cuts its hexadecimal form to 2 digits. The
    // query for the other binary types keeps all of them.
    if ($info['type'] === 'bit' && $this->settings->isEnabled('hex-blob')) {
      $info['type'] = 'binary';
    }

    // The parent class writes a vector as text, but its value is binary.
    if ($info['type'] === 'vector') {
      $info['is_blob'] = TRUE;
    }

    return $info;
  }

}
