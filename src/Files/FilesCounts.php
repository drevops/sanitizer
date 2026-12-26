<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Files;

use DrevOps\Sanitizer\Report\Report;

/**
 * Counts the files of a run by their action.
 */
class FilesCounts {

  /**
   * The numbers of files, keyed by the name of the action.
   *
   * @var array<string, int>
   */
  protected array $counts = [];

  /**
   * Count 1 file.
   */
  public function add(Action $action): void {
    $this->counts[$action->name] = $this->get($action) + 1;
  }

  /**
   * Create a report with the numbers.
   *
   * @param \DrevOps\Sanitizer\Files\FileWalker $walker
   *   The walker that gave the files, after its last file.
   */
  public function createReport(FileWalker $walker): Report {
    return (new Report())
      ->addCount('Files kept', $this->get(Action::Keep))
      ->addCount('Files replaced with a dummy', $this->get(Action::Dummy))
      ->addCount('Files replaced with a file of the project', $this->get(Action::File))
      ->addCount('Files left out', $this->get(Action::Exclude))
      ->addCount('Links left out', $walker->getLinksCount())
      ->addCount('Sockets, pipes and devices left out', $walker->getSpecialsCount());
  }

  /**
   * Get the number of files with an action.
   */
  protected function get(Action $action): int {
    return $this->counts[$action->name] ?? 0;
  }

}
