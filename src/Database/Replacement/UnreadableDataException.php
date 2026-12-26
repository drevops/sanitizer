<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Replacement;

/**
 * Thrown when a value inside JSON or serialized PHP can't be replaced safely.
 */
class UnreadableDataException extends \RuntimeException {}
