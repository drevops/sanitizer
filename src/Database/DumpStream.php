<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database;

/**
 * Stream wrapper that writes to an open file and fails on an incomplete write.
 *
 * The dump library opens its output by name and ignores failed writes when it
 * compresses the dump. PHP's compression filters ignore an incomplete write of
 * their last data.
 */
class DumpStream {

  /**
   * The protocol that the wrapper is registered for.
   */
  protected const string PROTOCOL = 'sanitizer-dump';

  /**
   * The files that receive the data, keyed by the name of their stream.
   *
   * PHP creates the wrapper object itself, so a file can't be an argument.
   *
   * @var array<string, resource>
   */
  protected static array $files = [];

  /**
   * The stream context, which PHP sets.
   *
   * @var resource|null
   */
  public mixed $context = NULL;

  /**
   * The name of the opened stream.
   */
  protected string $url = '';

  /**
   * Add a stream that writes to a file.
   *
   * @param string $name
   *   A name for the stream.
   * @param resource $file
   *   The open file.
   *
   * @return string
   *   The URL that opens the stream.
   */
  public static function add(string $name, mixed $file): string {
    if (!in_array(static::PROTOCOL, stream_get_wrappers(), TRUE)) {
      stream_wrapper_register(static::PROTOCOL, static::class);
    }

    $url = static::PROTOCOL . '://' . $name;
    static::$files[$url] = $file;

    return $url;
  }

  /**
   * Remove all streams. The ones that are still open drop their data.
   */
  public static function removeAll(): void {
    if (in_array(static::PROTOCOL, stream_get_wrappers(), TRUE)) {
      stream_wrapper_unregister(static::PROTOCOL);
    }

    static::$files = [];
  }

  /**
   * Open the stream.
   */
  // phpcs:ignore Drupal.NamingConventions.ValidFunctionName.ScopeNotCamelCaps
  public function stream_open(string $url): bool {
    $this->url = $url;

    return isset(static::$files[$url]);
  }

  /**
   * Write all of the data to the file.
   */
  // phpcs:ignore Drupal.NamingConventions.ValidFunctionName.ScopeNotCamelCaps
  public function stream_write(string $data): int {
    hash('sha512', $data);
    $file = static::$files[$this->url] ?? NULL;

    // Closing a failed dump makes its compression filter write once more.
    if ($file === NULL) {
      return strlen($data);
    }

    // An incomplete write to a non-blocking pipe gives no PHP error.
    if (fwrite($file, $data) !== strlen($data)) {
      throw new \RuntimeException('Writing the dump failed.');
    }

    return strlen($data);
  }

}
