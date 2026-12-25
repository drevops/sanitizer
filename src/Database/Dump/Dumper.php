<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Dump;

use DrevOps\Sanitizer\Database\DumpTarget;
use DrevOps\Sanitizer\Database\ExportException;

/**
 * Writes the dump that a plan describes.
 */
class Dumper {

  public function __construct(protected Connection $connection, protected RowTransformer $transformer = new RowTransformer()) {}

  /**
   * Write a dump.
   *
   * @throws \DrevOps\Sanitizer\Database\ExportException
   *   When reading or writing fails. A file is not created or replaced then.
   *   Standard output can have an incomplete dump.
   */
  public function dump(Plan $plan, DumpTarget $target): void {
    // A failed write is only a warning in PHP.
    set_error_handler(static fn(int $severity, string $message, string $file, int $line): never => throw new \ErrorException($message, 0, $severity, $file, $line));

    try {
      $stream = fopen($target->open(), 'wb') ?: throw new \RuntimeException('Opening the dump failed.');
      $this->write($plan, new SqlWriter($stream, $this->connection->getQuote()));
      fclose($stream);
      $target->commit();
    }
    catch (\Throwable $exception) {
      throw new ExportException($exception->getMessage(), 0, $exception);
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
        $writer->writeRows($table, $this->transform($table, $reader->read($table)));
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
   * Transform the rows of a table.
   *
   * @param \DrevOps\Sanitizer\Database\Dump\Table $table
   *   The table.
   * @param iterable<list<string|null>> $rows
   *   The rows.
   *
   * @return \Generator<int, list<string|null>>
   *   The transformed rows.
   */
  protected function transform(Table $table, iterable $rows): \Generator {
    foreach ($rows as $row) {
      yield $this->transformer->transform($table, $row);
    }
  }

}
