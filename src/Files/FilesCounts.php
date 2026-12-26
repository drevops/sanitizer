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
   * @param bool $is_in_place
   *   Whether the files were replaced in the source itself.
   */
  public function createReport(FileWalker $walker, bool $is_in_place = FALSE): Report {
    return (new Report())
      ->addCount('Files kept', $this->get(Action::Keep))
      ->addCount('Files replaced with a dummy', $this->get(Action::Dummy))
      ->addCount('Files replaced with a file of the project', $this->get(Action::File))
      ->addCount($is_in_place ? 'Files deleted' : 'Files left out', $this->get(Action::Exclude))
      ->addCount($is_in_place ? 'Links not changed' : 'Links left out', $walker->getLinksCount())
      ->addCount($is_in_place ? 'Sockets, pipes and devices not changed' : 'Sockets, pipes and devices left out', $walker->getSpecialsCount());
  }

  /**
   * Get the number of files with an action.
   */
  protected function get(Action $action): int {
    return $this->counts[$action->name] ?? 0;
  }

}
