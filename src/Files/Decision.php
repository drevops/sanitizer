<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Files;

/**
 * What happens to a file, and why.
 */
final readonly class Decision {

  /**
   * Construct a decision.
   *
   * @param \DrevOps\Sanitizer\Files\Action $action
   *   What the copy has in place of the file.
   * @param string|null $rule
   *   The pattern of the line that decided, or "--exclude=<pattern>". NULL when
   *   no line matches the file.
   * @param string|null $text
   *   The text for a generated dummy. NULL for the default text, and for every
   *   other action.
   * @param string|null $file
   *   Absolute path to the replacement file. NULL for every other action.
   */
  public function __construct(
    public Action $action,
    public ?string $rule = NULL,
    public ?string $text = NULL,
    public ?string $file = NULL,
  ) {}

}
