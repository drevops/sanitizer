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
   * The number of kept files that have more than 1 name.
   */
  protected int $linkedCount = 0;

  /**
   * Count 1 file.
   *
   * @param \DrevOps\Sanitizer\Files\Action $action
   *   What happens to the file.
   * @param array<array-key, int>|false $status
   *   The status of the file, from lstat() or fstat(). Only a kept file needs
   *   it, because the content of the others isn't in the result.
   */
  public function add(Action $action, array|false $status = FALSE): void {
    $this->counts[$action->name] = $this->get($action) + 1;

    if ($action === Action::Keep && ($status['nlink'] ?? 1) > 1) {
      $this->linkedCount++;
    }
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
    $report = new Report();

    // Every file of a backup can have a second name, so these files are kept.
    if ($this->linkedCount > 0) {
      $report->addWarning(sprintf('%d of the kept files have more than 1 name (hard links). The other name can be outside the source, so check that you can share their content.', $this->linkedCount));
    }

    return $report
      ->addCount('Files kept', $this->get(Action::Keep))
      ->addCount('Files replaced with a dummy', $this->get(Action::Dummy))
      ->addCount('Files replaced with a file of the project', $this->get(Action::File))
      ->addCount($is_in_place ? 'Files deleted' : 'Files left out', $this->get(Action::Exclude))
      ->addCount($is_in_place ? 'Links not changed' : 'Links left out', $walker->getLinksCount())
      ->addCount($is_in_place ? 'Sockets, pipes and devices not changed' : 'Sockets, pipes and devices left out', $walker->getSpecialsCount())
      ->addCount('Kept files with more than 1 name (hard links)', $this->linkedCount);
  }

  /**
   * Get the number of files with an action.
   */
  protected function get(Action $action): int {
    return $this->counts[$action->name] ?? 0;
  }

}
