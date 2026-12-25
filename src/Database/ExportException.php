<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database;

/**
 * An export with an accepted configuration failed.
 *
 * The message is shown to the user, so it never contains credentials or values
 * from the database.
 */
class ExportException extends \RuntimeException {

}
