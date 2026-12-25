<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Config;

/**
 * The configuration is missing or wrong.
 *
 * The message is shown to the user, so it never contains values from inside
 * the "gdpr_dump" and "map" sections.
 */
class ConfigException extends \RuntimeException {

}
