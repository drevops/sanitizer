<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Files;

use DrevOps\Sanitizer\Config\ConfigException;
use DrevOps\Sanitizer\Dummy\FileType;

/**
 * A path with wildcards, or a regular expression.
 *
 * It is compared with the whole path of a file, relative to the source.
 */
final readonly class Pattern {

  /**
   * Construct a pattern.
   *
   * @param string $expression
   *   The regular expression for PHP.
   * @param string|null $name
   *   The last part of a path with wildcards. NULL when the pattern doesn't
   *   limit the file name, or is a regular expression.
   */
  protected function __construct(protected string $expression, protected ?string $name = NULL) {}

  /**
   * Create a pattern from a line of the map.
   *
   * @throws \DrevOps\Sanitizer\Config\ConfigException
   *   When the pattern is wrong.
   */
  public static function fromMap(string $text): self {
    return str_starts_with($text, '/') ? self::fromExpression($text) : self::fromPath($text);
  }

  /**
   * Create a pattern from a path with wildcards.
   *
   * @throws \DrevOps\Sanitizer\Config\ConfigException
   *   When the path is wrong.
   */
  public static function fromPath(string $text): self {
    if ($text === '') {
      throw new ConfigException('A path pattern is empty.');
    }

    if (str_starts_with($text, '/')) {
      throw self::createException($text, 'a path cannot start with "/", because it is relative to the source directory');
    }

    if (str_ends_with($text, '/')) {
      throw self::createException($text, sprintf('it ends with "/". For every file in a directory, use "%s**"', $text));
    }

    $parts = explode('/', $text);
    $last = array_pop($parts);
    $expression = '';
    $previous = NULL;

    foreach ([...$parts, $last] as $part) {
      if (in_array($part, ['', '.', '..'], TRUE)) {
        throw self::createException($text, 'an empty part, "." or ".." is never in the path of a file');
      }

      if ($part !== '**' && str_contains($part, '**')) {
        throw self::createException($text, '"**" has to be a whole part of the path');
      }
    }

    foreach ($parts as $part) {
      // Repeated groups for the same directories make the comparison slow.
      if ($part !== '**' || $previous !== '**') {
        $expression .= $part === '**' ? '(?:[^/]++/)*' : self::quote($part) . '/';
      }

      $previous = $part;
    }

    $expression .= $last === '**' ? '.+' : self::quote($last);

    return new self('/^' . str_replace('/', '\/', $expression) . '$/isD', $last === '**' ? NULL : $last);
  }

  /**
   * Compare the pattern with a path.
   *
   * @return bool|null
   *   Whether the pattern matches. NULL when PHP can't compare them.
   */
  public function matches(string $path): ?bool {
    $result = preg_match($this->expression, $path);

    return $result === FALSE ? NULL : $result === 1;
  }

  /**
   * Check if the pattern can match a file of a type.
   *
   * @param string $type
   *   The type, as FileType::fromPath() returns it.
   *
   * @return bool
   *   FALSE when no file of the type can match. A regular expression always
   *   returns TRUE.
   */
  public function canMatchType(string $type): bool {
    if ($this->name === NULL) {
      return TRUE;
    }

    $position = strrpos($this->name, '*');

    if ($position === FALSE) {
      return FileType::fromPath($this->name) === $type;
    }

    // Every name here matches the pattern. The last wildcard can stand for any
    // part of the extension that isn't in the text after it.
    $prefix = str_replace('*', 'x', substr($this->name, 0, $position));
    $suffix = strtolower(substr($this->name, $position + 1));
    $names = [$prefix . 'x' . $suffix, $prefix . '.' . $suffix];

    foreach (FileType::getExtensions($type) as $extension) {
      if (str_ends_with('.' . $extension, $suffix)) {
        $names[] = $prefix . 'x.' . $extension;
      }
    }

    return array_any($names, static fn(string $name): bool => FileType::fromPath($name) === $type);
  }

  /**
   * Create a pattern from a regular expression.
   */
  protected static function fromExpression(string $text): self {
    if (!preg_match('~^/((?:[^/\\\\]|\\\\.)*+)/[iu]*$~sD', $text, $matches)) {
      throw self::createException($text, 'a regular expression has to end with "/", with only "i" or "u" after it, and "/" inside it is written "\/"');
    }

    if (strpbrk($matches[1], '\\^$*+?([{|') === FALSE) {
      throw self::createException($text, 'it is a regular expression that looks like a directory. A path does not start with "/". In a regular expression, use at least 1 of the characters \ ^ $ * + ? ( [ { |');
    }

    if (@preg_match($text, '') === FALSE) {
      throw self::createException($text, 'it is not a valid regular expression');
    }

    return new self($text);
  }

  /**
   * Get the expression for a part of a path with wildcards.
   */
  protected static function quote(string $part): string {
    // The slashes are escaped later, for the whole expression.
    return str_replace('\*', '[^/]*', preg_quote($part));
  }

  /**
   * Create the exception for a wrong pattern.
   */
  protected static function createException(string $text, string $reason): ConfigException {
    return new ConfigException(sprintf('The path pattern "%s" is wrong: %s.', $text, $reason));
  }

}
