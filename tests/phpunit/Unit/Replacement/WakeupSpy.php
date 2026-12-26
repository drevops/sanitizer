<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Tests\Unit\Replacement;

/**
 * Remembers if PHP created an object of this class from serialized data.
 */
final class WakeupSpy {

  /**
   * Whether an object was created.
   */
  public static bool $isCreated = FALSE;

  public function __wakeup(): void {
    self::$isCreated = TRUE;
  }

}
