<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Replacement;

/**
 * A key on the way to a value inside a list or a map.
 */
class PathNode {

  /**
   * The nodes of the keys below this one.
   *
   * @var array<array-key, \DrevOps\Sanitizer\Database\Replacement\PathNode>
   */
  public array $children = [];

  /**
   * The replacement for this key and everything below it, if it has its own.
   */
  public ?ReplacementInterface $replacement = NULL;

  /**
   * Whether a value had this key.
   */
  public bool $isFound = FALSE;

  /**
   * Get the node of a path, and create the missing ones on the way to it.
   *
   * @param string $path
   *   The keys, with dots between them.
   */
  public function add(string $path): self {
    $node = $this;

    foreach (explode('.', $path) as $key) {
      $node = $node->children[$key] ??= new self();
    }

    return $node;
  }

}
