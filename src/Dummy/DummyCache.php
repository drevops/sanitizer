<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Dummy;

use DrevOps\Sanitizer\Config\ConfigException;
use DrevOps\Sanitizer\Files\DirectoryPath;
use DrevOps\Sanitizer\Files\FileCallTrait;
use DrevOps\Sanitizer\Files\FilesException;
use DrevOps\Sanitizer\Report\Report;

/**
 * Keeps generated dummies in a directory, for this run and for later ones.
 *
 * A cache that cannot be used never fails a run. It finds nothing, saves
 * nothing and has a warning.
 */
class DummyCache {

  use FileCallTrait;

  /**
   * The permission bits that let other users write.
   */
  protected const int WRITABLE_BY_OTHERS = 0022;

  /**
   * The mode bits with the type of a file, and their value for a regular file.
   */
  protected const int TYPE_MASK = 0170000;
  protected const int TYPE_FILE = 0100000;

  /**
   * The largest entry to read or save, in bytes.
   *
   * A damaged entry of any size must not use up the memory of the run.
   */
  protected const int MAX_SIZE = 16 * 1024 * 1024;

  /**
   * The length of the checksum at the start of an entry.
   */
  protected const int CHECKSUM_LENGTH = 64;

  /**
   * Absolute path to the directory, with links resolved.
   */
  protected string $directory = '';

  /**
   * The user that the files of this run belong to.
   */
  protected int $owner = 0;

  /**
   * Whether entries can be read.
   */
  protected bool $isReadable = FALSE;

  /**
   * The first problem of the run, or NULL if there is none.
   */
  protected ?string $problem = NULL;

  /**
   * Construct a cache.
   *
   * @param string|null $path
   *   Path to the directory. NULL when no directory is known.
   * @param string $version
   *   The version of the app. An entry of another version is not used.
   */
  public function __construct(protected ?string $path, protected string $version) {}

  /**
   * Get the directory for a run that does not name one.
   *
   * @return string|null
   *   The path, or NULL when the user has no home directory.
   */
  public static function getDefaultPath(): ?string {
    foreach (['XDG_CACHE_HOME' => '', 'HOME' => '/.cache'] as $variable => $suffix) {
      $directory = (string) getenv($variable);

      if (str_starts_with($directory, '/')) {
        return rtrim($directory, '/') . $suffix . '/sanitizer';
      }
    }

    return NULL;
  }

  /**
   * Check the directory, and create it if it does not exist.
   *
   * @param list<string> $copied
   *   Paths to the source and the target. An entry in one of them would become
   *   a part of the copy.
   *
   * @throws \DrevOps\Sanitizer\Config\ConfigException
   *   When the directory is inside the source or the target.
   */
  public function open(array $copied): void {
    if ($this->path === NULL) {
      $this->problem = 'No cache directory is known, because the "HOME" variable is not set. Set "--cache-dir".';

      return;
    }

    // For a URL, even file_exists() can connect to the server.
    if (str_contains($this->path, '://')) {
      throw new ConfigException(sprintf('The cache directory "%s" is a URL, not a path.', $this->path));
    }

    $this->directory = DirectoryPath::resolve($this->path);

    foreach ($copied as $directory) {
      if (DirectoryPath::isInside($this->directory, $directory)) {
        throw new ConfigException(sprintf('The cache directory "%s" is inside the source or the target. Set "--cache-dir" to another directory.', $this->path));
      }
    }

    try {
      $this->prepareDirectory();
      $this->isReadable = TRUE;
    }
    catch (FilesException $exception) {
      $this->problem = $exception->getMessage();
    }
  }

  /**
   * Read an entry.
   *
   * @param string $key
   *   Everything that the content depends on, except the version of the app.
   *
   * @return string|null
   *   The content, or NULL when there is no complete entry.
   */
  public function read(string $key): ?string {
    // Without "n", opening a named pipe blocks until something writes to it.
    $handle = $this->isReadable ? @fopen($this->getFile($key), 'rbn') : FALSE;

    if ($handle === FALSE) {
      return NULL;
    }

    $status = fstat($handle);
    $data = $status !== FALSE && ($status['mode'] & self::TYPE_MASK) === self::TYPE_FILE && $status['size'] <= self::MAX_SIZE && $this->isPrivate($status) ? (string) @stream_get_contents($handle, self::MAX_SIZE) : '';
    fclose($handle);
    $content = substr($data, self::CHECKSUM_LENGTH);

    return hash_equals($this->createChecksum($key, $content), substr($data, 0, self::CHECKSUM_LENGTH)) ? $content : NULL;
  }

  /**
   * Save an entry. After the first failure, nothing more is saved.
   *
   * @param string $key
   *   Everything that the content depends on, except the version of the app.
   * @param string $content
   *   The content.
   */
  public function write(string $key, string $content): void {
    if ($this->problem !== NULL || !$this->isReadable || self::CHECKSUM_LENGTH + strlen($content) > self::MAX_SIZE) {
      return;
    }

    $temporary = $this->createTemporaryName();

    try {
      $this->createFile($temporary, $this->createChecksum($key, $content) . $content);
      // Another run can save the same entry at the same time. Each rename
      // replaces the whole file.
      $this->call($this->getWriteError(), fn(): bool => rename($temporary, $this->getFile($key)));
    }
    catch (FilesException $exception) {
      @unlink($temporary);
      $this->problem = $exception->getMessage();
    }
  }

  /**
   * Get the warning about dummies that were not saved.
   *
   * @return string|null
   *   The warning, or NULL when the cache works.
   */
  public function getWarning(): ?string {
    return $this->problem === NULL ? NULL : 'Dummy files were not saved for later runs. ' . Report::escapeControls($this->problem);
  }

  /**
   * Create the directory, and refuse one that is not safe to use.
   */
  protected function prepareDirectory(): void {
    // Another run can create the directory at the same time, which makes this
    // fail. The second attempt gives the reason of any other failure.
    if (!is_dir($this->directory) && !@mkdir($this->directory, 0700, TRUE) && !is_dir($this->directory)) {
      $this->call($this->getWriteError(), fn(): bool => mkdir($this->directory, 0700, TRUE));
    }

    // The owner of a new file is the user of this run. PHP has no other way to
    // get it without an extension.
    $temporary = $this->createTemporaryName();

    try {
      $this->owner = $this->createFile($temporary, '');
    }
    finally {
      @unlink($temporary);
    }

    clearstatcache(TRUE);
    $status = @stat($this->directory);

    if ($status === FALSE || !$this->isPrivate($status)) {
      throw new FilesException(sprintf('Other users can write to "%s", or it belongs to one of them.', $this->path));
    }
  }

  /**
   * Create a file that only its owner has access to.
   *
   * @return int
   *   The user that the file belongs to.
   */
  protected function createFile(string $file, string $data): int {
    $umask = umask(0077);

    try {
      $handle = $this->call($this->getWriteError(), static fn(): mixed => fopen($file, 'xb'));
    }
    finally {
      umask($umask);
    }

    try {
      $this->call($this->getWriteError(), static fn(): bool => fwrite($handle, $data) === strlen($data));

      return (int) (fstat($handle)['uid'] ?? -1);
    }
    finally {
      fclose($handle);
    }
  }

  /**
   * Tell whether only the user of this run can write to a file or directory.
   *
   * @param array<array-key, int> $status
   *   The result of stat() or fstat().
   */
  protected function isPrivate(array $status): bool {
    return $status['uid'] === $this->owner && ($status['mode'] & self::WRITABLE_BY_OTHERS) === 0;
  }

  /**
   * Create the checksum of an entry.
   *
   * It includes the key, so an entry under the name of another one is refused.
   */
  protected function createChecksum(string $key, string $content): string {
    return hash('sha256', hash('sha256', $this->version . "\0" . $key) . $content);
  }

  /**
   * Get the path to an entry. The name shows nothing of the key.
   */
  protected function getFile(string $key): string {
    return $this->directory . '/dummy-' . hash('sha256', $this->version . "\0" . $key);
  }

  /**
   * Create the path to a temporary file in the directory.
   */
  protected function createTemporaryName(): string {
    return $this->directory . '/.sanitizer-' . bin2hex(random_bytes(8)) . '.tmp';
  }

  /**
   * Get the start of the message for a failed write.
   */
  protected function getWriteError(): string {
    return sprintf('Cannot write to the cache directory "%s"', $this->path);
  }

}
