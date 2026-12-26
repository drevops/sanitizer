<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Config;

/**
 * The configuration is missing or wrong.
 *
 * The message is shown to the user, so it never contains the value of a
 * parameter or a condition of a rule.
 */
class ConfigException extends \RuntimeException {

}
