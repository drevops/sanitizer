<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Files;

use AlexSkrypnyk\File\File;
use DrevOps\Sanitizer\Config\ConfigException;
use DrevOps\Sanitizer\Process\CleanupProcess;

/**
 * The directory that a sanitized copy is written to.
 *
 * It has a marker file until the copy is complete. While the marker is there,
 * everything in the directory belongs to the run and is removed with it.
 */
class FilesTarget {

  use FileCallTrait;

  /**
   * Removes an incomplete copy.
   *
   * The arguments are the directory, the name of the marker, and "new" when the
   * run created the directory. The marker goes last, so it stays for as long as
   * there is anything else to remove.
   */
  protected const string CLEANUP_SCRIPT = '[ -f "$1/$2" ] || exit 0; cd -- "$1" && find . ! -name . ! -name "$2" -prune -exec rm -rf -- {} + && rm -f -- "$2" && cd / && [ "$3" = new ] && rmdir -- "$1"';

  /**
   * Absolute path to the directory, with links resolved.
   */
  protected string $target = '';

  /**
   * Absolute path to the source, with links resolved.
   */
  protected string $source = '';

  /**
   * The name of the marker file, or an empty string if there is none.
   */
  protected string $marker = '';

  /**
   * Whether an incomplete copy is removed together with the directory.
   */
  protected bool $isCreated = FALSE;

  /**
   * The umask of the app, or NULL when the target isn't open.
   */
  protected ?int $umask = NULL;

  /**
   * Construct a target.
   *
   * @param string $path
   *   Path to a directory that is empty or doesn't exist.
   * @param \DrevOps\Sanitizer\Process\CleanupProcess $cleanupProcess
   *   Removes an incomplete copy if the app is stopped.
   */
  public function __construct(protected string $path, protected CleanupProcess $cleanupProcess = new CleanupProcess()) {}

  /**
   * Check the directory, and create it if it doesn't exist.
   *
   * @param string $source
   *   Absolute path to the source, with links resolved.
   *
   * @throws \DrevOps\Sanitizer\Config\ConfigException
   *   When the directory can't be used. Nothing is changed.
   * @throws \DrevOps\Sanitizer\Files\FilesException
   *   When the directory can't be read or written.
   */
  public function open(string $source): void {
    if ($this->path === '') {
      throw new ConfigException('The path to the target directory is empty.');
    }

    // For a URL, even file_exists() can connect to the server.
    if (str_contains($this->path, '://')) {
      throw new ConfigException(sprintf('The target "%s" is a URL, not a path.', $this->path));
    }

    $is_new = !file_exists($this->path) && !is_link($this->path);
    $this->source = $source;
    $this->target = $this->resolve($is_new);

    if (!$is_new) {
      $this->checkEmpty();
    }

    $this->umask = umask(0077);

    if ($is_new) {
      $this->call($this->getWriteError(), fn(): bool => mkdir($this->target));
      $this->isCreated = TRUE;
      $this->setPermissions($this->target, 0777);
    }

    $marker = '.sanitizer-' . bin2hex(random_bytes(8)) . '.tmp';
    fclose($this->call($this->getWriteError(), fn(): mixed => fopen($this->target . '/' . $marker, 'xb')));

    try {
      // Of 2 runs that start at the same time, at least 1 finds the marker of
      // the other here. Neither has written anything else yet.
      $this->checkEmpty($marker);
    }
    catch (\Throwable $exception) {
      @unlink($this->target . '/' . $marker);

      throw $exception;
    }

    $this->marker = $marker;
    $this->cleanupProcess->start(static::CLEANUP_SCRIPT, [$this->target, $marker, $is_new ? 'new' : '']);
  }

  /**
   * Write 1 file, and the directories above it that don't exist yet.
   *
   * @param string $path
   *   The path of the file, relative to the target.
   * @param iterable<string> $chunks
   *   The content.
   * @param int $permissions
   *   The permissions of the original. The umask applies to them.
   */
  public function write(string $path, iterable $chunks, int $permissions): void {
    $this->createDirectory(dirname($path));

    $file = $this->target . '/' . $path;
    // An existing file is an error. On a file system that ignores case, 2 files
    // of the source can have the same name.
    $handle = $this->call($this->getWriteError($path), static fn(): mixed => fopen($file, 'xb'));

    try {
      foreach ($chunks as $chunk) {
        $this->call($this->getWriteError($path), static fn(): bool => fwrite($handle, $chunk) === strlen($chunk));
      }
    }
    finally {
      fclose($handle);
    }

    $this->setPermissions($file, $permissions);
  }

  /**
   * Mark the copy as complete.
   */
  public function commit(): void {
    $this->call($this->getWriteError(), fn(): bool => unlink($this->target . '/' . $this->marker));
    $this->marker = '';
    $this->isCreated = FALSE;
  }

  /**
   * Close the target. Without a commit, this removes everything in it.
   */
  public function close(): void {
    try {
      if ($this->marker !== '') {
        $names = array_diff(@scandir($this->target) ?: [], ['.', '..', $this->marker]);
        File::remove(array_map(fn(string $name): string => $this->target . '/' . $name, $names));
        @unlink($this->target . '/' . $this->marker);
      }

      if ($this->isCreated) {
        @rmdir($this->target);
      }
    }
    catch (\Throwable) {
      // The error that ended the run is the one to show. The marker is still
      // there, so the cleanup process tries again.
    }
    finally {
      $this->marker = '';
      $this->isCreated = FALSE;
      $this->cleanupProcess->stop();

      if ($this->umask !== NULL) {
        umask($this->umask);
        $this->umask = NULL;
      }
    }
  }

  /**
   * Get the absolute path to the directory, and refuse a wrong one.
   */
  protected function resolve(bool $is_new): string {
    if (!$is_new && !is_dir($this->path)) {
      throw new ConfigException(sprintf('The target "%s" is not a directory.', $this->path));
    }

    $existing = realpath($is_new ? dirname($this->path) : $this->path);

    if ($existing === FALSE || !is_dir($existing)) {
      throw new ConfigException(sprintf('The target "%s" cannot be created, because the directory above it does not exist.', $this->path));
    }

    if ($this->isInSource($existing)) {
      throw new ConfigException(sprintf('The target "%s" is inside the source.', $this->path));
    }

    return $is_new ? rtrim($existing, '/') . '/' . basename($this->path) : $existing;
  }

  /**
   * Tell whether a directory is the source or is anywhere below it.
   *
   * Compares the directories themselves. The same directory can have 2 paths,
   * for example on a file system that ignores case.
   */
  protected function isInSource(string $directory): bool {
    $source = stat($this->source);

    do {
      $status = stat($directory);

      if ($source !== FALSE && $status !== FALSE && $status['ino'] === $source['ino'] && $status['dev'] === $source['dev']) {
        return TRUE;
      }

      $child = $directory;
      $directory = dirname($directory);
    } while ($directory !== $child);

    return FALSE;
  }

  /**
   * Refuse a directory that has anything in it.
   *
   * @param string|null $marker
   *   The name of a file to ignore.
   */
  protected function checkEmpty(?string $marker = NULL): void {
    $handle = $this->call(sprintf('Cannot read "%s"', $this->path), fn(): mixed => opendir($this->target));

    try {
      while (($name = readdir($handle)) !== FALSE) {
        if (!in_array($name, ['.', '..', $marker], TRUE)) {
          throw new ConfigException(sprintf('The target "%s" is not empty.', $this->path));
        }
      }
    }
    finally {
      closedir($handle);
    }
  }

  /**
   * Create a directory with the permissions of the original one.
   *
   * @param string $path
   *   The path of the directory, relative to the target.
   */
  protected function createDirectory(string $path): void {
    $directory = $this->target . '/' . $path;

    if ($path === '.' || is_dir($directory)) {
      return;
    }

    $this->createDirectory(dirname($path));
    $this->call($this->getWriteError($path), static fn(): bool => mkdir($directory));
    // The run has to write into the directory, also when the site can't.
    $this->setPermissions($directory, (int) @fileperms($this->source . '/' . $path) | 0700);
  }

  /**
   * Set the permissions of a file or a directory, limited by the umask.
   *
   * Some file systems have no permissions and refuse this. Without it, only the
   * owner has access.
   */
  protected function setPermissions(string $path, int $permissions): void {
    @chmod($path, $permissions & 0777 & ~(int) $this->umask);
  }

  /**
   * Get the start of the message for a failed write.
   */
  protected function getWriteError(string $path = ''): string {
    return sprintf('Cannot write "%s"', rtrim($this->path, '/') . ($path === '' ? '' : '/' . $path));
  }

}
