<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Files;

/**
 * The files can't be read or written.
 *
 * The message is shown to the user, so it never contains the content of a file.
 */
class FilesException extends \RuntimeException {

}
