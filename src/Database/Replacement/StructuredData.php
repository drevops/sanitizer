<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database\Replacement;

/**
 * Replaces values inside a list or a map that a column has as text.
 *
 * A value that can't be read is emptied, because it can have real data that
 * the paths don't reach.
 */
abstract class StructuredData implements ReplacementInterface {

  /**
   * The highest number of lists and maps inside each other.
   */
  protected const int MAX_DEPTH = 512;

  /**
   * The highest number of bytes that the replacements of 1 value can write.
   *
   * The server accepts no larger packet, so it can't load a larger value.
   */
  protected const int MAX_SIZE = 1024 * 1024 * 1024;

  /**
   * The highest number of bytes in a character.
   */
  protected const int CHARACTER_SIZE = 4;

  /**
   * The start of the tree that has the paths.
   */
  protected PathNode $root;

  /**
   * The nodes that have a replacement, keyed by their path.
   *
   * @var array<array-key, \DrevOps\Sanitizer\Database\Replacement\PathNode>
   */
  protected array $nodes = [];

  /**
   * The number of values that were emptied.
   */
  protected int $emptiedCount = 0;

  /**
   * The IDs of the PHP references in the current value, as keys.
   *
   * @var array<string, true>
   */
  protected array $references = [];

  /**
   * The highest number of bytes to write for this column.
   */
  protected int $maxSize;

  /**
   * The number of bytes that the replacements wrote for the current value.
   */
  protected int $size = 0;

  /**
   * Create a replacement.
   *
   * @param array<array-key, \DrevOps\Sanitizer\Database\Replacement\ReplacementInterface> $replacements
   *   The replacements, keyed by the path of the values. A path is the keys on
   *   the way to the value, with dots between them.
   * @param int $max_length
   *   The highest number of characters or bytes that the column can have.
   */
  public function __construct(array $replacements, int $max_length = PHP_INT_MAX) {
    $this->maxSize = min($max_length, intdiv(static::MAX_SIZE, static::CHARACTER_SIZE)) * static::CHARACTER_SIZE;
    $this->root = new PathNode();

    foreach ($replacements as $path => $replacement) {
      $this->nodes[$path] = $this->root->add((string) $path);
      $this->nodes[$path]->replacement = $replacement;
    }
  }

  /**
   * Read the value.
   *
   * It can throw any exception for a damaged value.
   */
  abstract protected function decode(string $value): mixed;

  /**
   * Write a list or a map.
   *
   * @param array<array-key, mixed>|\stdClass $data
   *   The list or map.
   */
  abstract protected function encode(array|\stdClass $data): string;

  /**
   * Get an empty map.
   */
  abstract protected function getEmpty(): string;

  /**
   * {@inheritdoc}
   */
  public function replace(string|int|float|bool $value, array $row): string {
    if ($value === '') {
      return '';
    }

    try {
      $data = $this->read((string) $value);
      $this->references = [];
      $this->size = 0;
      $data = $this->replaceIn($data, $this->root, NULL, $row, 1);

      return $this->encode($data);
    }
    catch (UnreadableDataException | \JsonException) {
      $this->emptiedCount++;

      return $this->getEmpty();
    }
  }

  /**
   * Get the paths that no value had.
   *
   * @return list<string>
   *   The paths.
   */
  public function getMissingPaths(): array {
    return array_map(strval(...), array_keys(array_filter($this->nodes, static fn(PathNode $node): bool => !$node->isFound)));
  }

  /**
   * Get the number of values that were emptied.
   */
  public function getEmptiedCount(): int {
    return $this->emptiedCount;
  }

  /**
   * Read a value that has to be a list or a map.
   *
   * @return array<array-key, mixed>|\stdClass
   *   The list or map.
   */
  protected function read(string $value): array|\stdClass {
    // PHP only warns about some damaged values, and returns a part of them.
    set_error_handler(static fn(): never => throw new UnreadableDataException());

    try {
      $data = $this->decode($value);
    }
    catch (\Throwable $exception) {
      throw new UnreadableDataException('', 0, $exception);
    }
    finally {
      restore_error_handler();
    }

    return is_array($data) || $data instanceof \stdClass ? $data : throw new UnreadableDataException();
  }

  /**
   * Replace the values in a list or a map.
   *
   * @param array<array-key, mixed>|\stdClass $data
   *   The list or map.
   * @param \DrevOps\Sanitizer\Database\Replacement\PathNode|null $node
   *   The node of the list or map. NULL when no path leads to it.
   * @param \DrevOps\Sanitizer\Database\Replacement\ReplacementInterface|null $inherited
   *   The replacement of the longest path above the items.
   * @param list<string|null> $row
   *   The real values of the row.
   * @param int $depth
   *   The number of lists and maps that the items are in.
   *
   * @return array<array-key, mixed>|\stdClass
   *   The list or map with the replaced values.
   */
  protected function replaceIn(array|\stdClass $data, ?PathNode $node, ?ReplacementInterface $inherited, array $row, int $depth): array|\stdClass {
    if ($depth > self::MAX_DEPTH) {
      throw new UnreadableDataException();
    }

    $items = (array) $data;

    // Without a replacement for the whole list, only the paths matter.
    $keys = $inherited instanceof ReplacementInterface ? array_keys($items) : array_keys(array_intersect_key($node->children ?? [], $items));

    foreach ($keys as $key) {
      $child = $node?->children[$key] ?? NULL;
      $replacement = $child->replacement ?? $inherited;

      if ($child instanceof PathNode) {
        $child->isFound = TRUE;
      }

      $this->checkReference($items, $key);
      $item = $items[$key];

      if (is_array($item) || $item instanceof \stdClass) {
        $items[$key] = $this->replaceIn($item, $child, $replacement, $row, $depth + 1);
      }
      elseif (is_scalar($item) && $replacement instanceof ReplacementInterface && !$replacement instanceof Keep) {
        $items[$key] = $replacement->replace($this->getValue($item), $row);
        $this->addSize($items[$key]);
      }
      elseif (is_object($item) || (is_scalar($item) && $item !== '' && ($child->children ?? []) !== [])) {
        // A path leads into the item, but it is not a list or a map.
        throw new UnreadableDataException();
      }
    }

    return is_array($data) ? $items : (object) $items;
  }

  /**
   * Count the size of a new item, and refuse one that can't fit the column.
   *
   * The same text can be written for every item, so the size is checked before
   * the whole value is in memory.
   */
  protected function addSize(string|int|float|bool|null $item): void {
    $this->size += strlen((string) $item);

    if ($this->size > $this->maxSize) {
      throw new \UnexpectedValueException('The new value is too long for the column.');
    }
  }

  /**
   * Get the real value of an item for its replacement.
   */
  protected function getValue(string|int|float|bool $item): string|int|float|bool {
    return $item;
  }

  /**
   * Refuse a PHP reference that leads to the same item again.
   *
   * Serialized PHP can have 1 value in many places, even inside itself, and the
   * places can have different replacements.
   *
   * @param array<array-key, mixed> $items
   *   The list or map that has the item.
   * @param int|string $key
   *   The key of the item.
   */
  protected function checkReference(array $items, int|string $key): void {
    $id = \ReflectionReference::fromArrayElement($items, $key)?->getId();

    if ($id === NULL) {
      return;
    }

    if (isset($this->references[$id])) {
      throw new UnreadableDataException();
    }

    $this->references[$id] = TRUE;
  }

}
