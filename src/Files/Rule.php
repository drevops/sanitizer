<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Files;

/**
 * The decision for the files that match a pattern.
 */
final readonly class Rule {

  public function __construct(public Pattern $pattern, public Decision $decision) {}

}
