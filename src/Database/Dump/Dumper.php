<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Dump;

use DrevOps\Sanitizer\Database\DumpTarget;
use DrevOps\Sanitizer\Database\ExportException;
use DrevOps\Sanitizer\Report\Report;

/**
 * Writes the dump that a plan describes.
 */
class Dumper {

  public function __construct(protected Connection $connection) {}

  /**
   * Write a dump.
   *
   * @throws \DrevOps\Sanitizer\Database\ExportException
   *   When reading, replacing or writing fails. A file is not created or
   *   replaced then. Standard output can have an incomplete dump.
   */
  public function dump(Plan $plan, DumpTarget $target): void {
    // A failed write is only a warning in PHP. A deprecated function still
    // works, and its message must not get into a dump on standard output.
    set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
      if ($severity === E_DEPRECATED || $severity === E_USER_DEPRECATED) {
        return TRUE;
      }

      throw new \ErrorException($message, 0, $severity, $file, $line);
    });

    try {
      $this->write($plan, new SqlWriter($target->open(), $this->connection->getQuote()));
      $target->commit();
    }
    catch (\Throwable $exception) {
      throw new ExportException(Report::escapeControls($exception->getMessage()), 0, $exception);
    }
    finally {
      $target->close();
      restore_error_handler();
    }
  }

  /**
   * Write the parts of the dump in the order they can be loaded in.
   */
  protected function write(Plan $plan, SqlWriter $writer): void {
    $reader = new RowReader($this->connection);
    $writer->writeHeader();

    foreach ($plan->getTables() as $table) {
      $writer->writeTable($table);

      if ($plan->hasRows($table)) {
        $rows = $reader->read($table, $plan->getCondition($table));
        $replacers = $plan->getReplacers($table);
        $writer->writeRows($table, $replacers === [] ? $rows : $this->transform($rows, new RowTransformer($replacers)));
      }
    }

    // After the rows, so loading the rows doesn't run the triggers.
    foreach ($plan->getTriggers() as $trigger) {
      $writer->writeTrigger($trigger);
    }

    $writer->writeViews($plan->getViews());
    $writer->writeFooter();
  }

  /**
   * Transform rows.
   *
   * @param iterable<list<string|null>> $rows
   *   The rows.
   * @param \DrevOps\Sanitizer\Database\Dump\RowTransformer $transformer
   *   The transformer of their table.
   *
   * @return \Generator<int, list<string|null>>
   *   The transformed rows.
   */
  protected function transform(iterable $rows, RowTransformer $transformer): \Generator {
    foreach ($rows as $row) {
      yield $transformer->transform($row);
    }
  }

}
