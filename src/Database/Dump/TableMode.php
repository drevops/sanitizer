<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Dump;

/**
 * What a dump has of a table.
 */
enum TableMode {

  // The structure and the rows.
  case Copy;

  // The structure without the rows.
  case Structure;

  // Nothing.
  case Exclude;

}
