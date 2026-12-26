<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Files;

/**
 * What the copy has in place of a file.
 */
enum Action {

  // The real content.
  case Keep;

  // Generated content of the same type.
  case Dummy;

  // The content of a file of the project.
  case File;

  // Nothing.
  case Exclude;

}
