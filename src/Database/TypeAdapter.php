<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database;

use Druidfi\Mysqldump\TypeAdapter\TypeAdapterMysql;

/**
 * Removes the definer from every view when the "skip_definer" setting is on.
 *
 * The parent class leaves it in views that have "SQL SECURITY INVOKER".
 */
class TypeAdapter extends TypeAdapterMysql {

  /**
   * {@inheritdoc}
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

}
