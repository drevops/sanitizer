<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Dummy;

/**
 * The type of a file, which comes from its extension.
 *
 * A type is a lowercase extension, or an empty string for a file without one.
 */
final class FileType {

  /**
   * The types of the extensions that share the type of another extension.
   */
  protected const array ALIASES = [
    'htm' => 'html',
    'jar' => 'zip',
    'jfif' => 'jpg',
    'jpe' => 'jpg',
    'jpeg' => 'jpg',
    'log' => 'txt',
    'm4v' => 'mp4',
    'md' => 'txt',
    'mpeg' => 'mpg',
    'oga' => 'ogg',
    'tbz' => 'tar.bz2',
    'tbz2' => 'tar.bz2',
    'text' => 'txt',
    'tgz' => 'tar.gz',
    'tsv' => 'csv',
    'txz' => 'tar.xz',
    'yaml' => 'yml',
  ];

  /**
   * Get the type of a file from its path.
   */
  public static function fromPath(string $path): string {
    if (!preg_match('/\.(tar\.(?:bz2|gz|xz)|[^.\/]+)$/D', strtolower($path), $matches)) {
      return '';
    }

    return self::ALIASES[$matches[1]] ?? $matches[1];
  }

  /**
   * Get the extensions that a type has.
   *
   * @return list<string>
   *   The extensions. Empty for the type of a file without one.
   */
  public static function getExtensions(string $type): array {
    return $type === '' ? [] : [$type, ...array_keys(self::ALIASES, $type, TRUE)];
  }

}
