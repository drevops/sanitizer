<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database;

use DrevOps\Sanitizer\Process\CleanupProcess;
use Symfony\Component\Process\Process;

/**
 * The file or stream that a dump is written to.
 *
 * A file gets its name only when the dump is complete. Until then, the dump is
 * in a temporary file in the same directory. Standard output, devices and pipes
 * are written directly.
 *
 * PHP warnings must be turned into exceptions while a target is in use.
 */
class DumpTarget {

  /**
   * Removes the file in its first argument.
   */
  protected const string CLEANUP_SCRIPT = 'rm -f -- "$1"';

  /**
   * The mode bits with the type of a file, and their values for 2 types.
   */
  protected const int TYPE_MASK = 0170000;
  protected const int TYPE_LINK = 0120000;
  protected const int TYPE_PIPE = 0010000;

  /**
   * The permission bits that let other users write.
   */
  protected const int WRITABLE_BY_OTHERS = 0022;

  /**
   * The open file.
   *
   * @var resource|null
   */
  protected mixed $file = NULL;

  /**
   * Path to the file to create, with links resolved.
   */
  protected string $target = '';

  /**
   * Path to the temporary file, or an empty string if there is none.
   */
  protected string $temporary = '';

  /**
   * Create a target.
   *
   * @param string $path
   *   Path to a file, or "php://stdout".
   * @param \DrevOps\Sanitizer\Process\CleanupProcess $cleanupProcess
   *   Removes the temporary file if the app is stopped.
   */
  public function __construct(protected string $path, protected CleanupProcess $cleanupProcess = new CleanupProcess()) {}

  /**
   * Open the target.
   *
   * @return resource
   *   The open file to write the dump to.
   *
   * @throws \RuntimeException
   *   When the target can't be written, or it is a link or a pipe that another
   *   user can have put there.
   */
  public function open(): mixed {
    if ($this->path === 'php://stdout') {
      return $this->file = $this->openFile($this->path, 'wb');
    }

    clearstatcache(TRUE);

    if (is_link($this->path) || file_exists($this->path)) {
      $this->checkOwner($this->path, lstat($this->path));
    }

    if (!file_exists($this->path) || is_file($this->path)) {
      return $this->file = $this->createTemporary();
    }

    $file = $this->openFile($this->path, 'wb');
    $this->file = $file;
    // A link can lead to a pipe, and the pipe can be replaced before it is
    // opened.
    $this->checkOwner(realpath($this->path) ?: $this->path, fstat($file));

    return $file;
  }

  /**
   * Finish a complete dump and give the file its name.
   */
  public function commit(): void {
    if ($this->file === NULL) {
      throw new \LogicException('The dump target is not open.');
    }

    if ($this->temporary === '') {
      return;
    }

    // Some file systems report a failed write only here.
    if (!fsync($this->file)) {
      throw new \RuntimeException(sprintf('Cannot write "%s" to the disk.', $this->path));
    }

    rename($this->temporary, $this->target);
    $this->temporary = '';
  }

  /**
   * Close the target. Without a commit, this removes the temporary file.
   */
  public function close(): void {
    // A warning here must not replace the error that ended the dump.
    set_error_handler(static fn(): bool => TRUE);

    try {
      if ($this->temporary !== '') {
        unlink($this->temporary);
        $this->temporary = '';
      }

      if ($this->file !== NULL) {
        fclose($this->file);
        $this->file = NULL;
      }

      $this->cleanupProcess->stop();
    }
    finally {
      restore_error_handler();
    }
  }

  /**
   * Refuse a link or a pipe that another user can have put in a shared place.
   *
   * @param string $path
   *   The path of the link or pipe.
   * @param array<array-key, int>|false $status
   *   Its status.
   */
  protected function checkOwner(string $path, array|false $status): void {
    if ($status === FALSE || !in_array($status['mode'] & static::TYPE_MASK, [static::TYPE_LINK, static::TYPE_PIPE], TRUE)) {
      return;
    }

    $directory = dirname($path);

    if ((fileperms($directory) & static::WRITABLE_BY_OTHERS) !== 0 && !in_array($status['uid'], $this->getTrustedUsers($directory), TRUE)) {
      throw new \RuntimeException(sprintf('Cannot write "%s", because it is a link or a pipe of another user.', $this->path));
    }
  }

  /**
   * Get the users who can put a link or a pipe in a directory for the dump.
   *
   * @return list<int|false>
   *   The user of the run and the owner of the directory.
   */
  protected function getTrustedUsers(string $directory): array {
    $user = match (TRUE) {
      function_exists('posix_geteuid') => posix_geteuid(),
      is_dir('/proc/self') => fileowner('/proc/self'),
      default => (int) (new Process(['id', '-u']))->mustRun()->getOutput(),
    };

    return [$user, fileowner($directory)];
  }

  /**
   * Create the temporary file next to the target.
   *
   * @return resource
   *   The open file.
   */
  protected function createTemporary(): mixed {
    // A rename would replace a link instead of the file that it points to.
    $target = is_link($this->path) ? realpath($this->path) : $this->path;

    if ($target === FALSE) {
      throw new \RuntimeException(sprintf('Cannot write "%s", because it is a link to a missing file.', $this->path));
    }

    $this->target = $target;
    $temporary = dirname($target) . '/.sanitizer-' . bin2hex(random_bytes(8)) . '.tmp';

    // The process starts first, so the file never exists without it.
    $this->cleanupProcess->start(static::CLEANUP_SCRIPT, [$temporary]);
    $umask = umask(0177);

    try {
      $file = $this->openFile($temporary, 'xb');
    }
    finally {
      umask($umask);
    }

    $this->temporary = $temporary;

    return $file;
  }

  /**
   * Open a file for writing.
   *
   * @return resource
   *   The open file.
   */
  protected function openFile(string $path, string $mode): mixed {
    try {
      $file = fopen($path, $mode);
    }
    catch (\ErrorException $exception) {
      $reason = preg_replace('/^.*Failed to open stream: /s', '', $exception->getMessage());

      throw new \RuntimeException(sprintf('Cannot write "%s": %s.', $this->path, $reason), 0, $exception);
    }

    return $file ?: throw new \RuntimeException(sprintf('Cannot write "%s".', $this->path));
  }

}
