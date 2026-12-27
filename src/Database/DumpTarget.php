<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Database;

use DrevOps\Sanitizer\Files\OpenFileTrait;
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

  use OpenFileTrait;

  /**
   * Removes the file in its first argument.
   */
  protected const string CLEANUP_SCRIPT = 'rm -f -- "$1"';

  /**
   * The mode bits with the type of a file, and their values for 3 types.
   */
  protected const int TYPE_MASK = 0170000;
  protected const int TYPE_LINK = 0120000;
  protected const int TYPE_PIPE = 0010000;
  protected const int TYPE_FILE = 0100000;

  /**
   * The highest number of links to follow to the file.
   */
  protected const int MAX_LINKS = 40;

  /**
   * The permission bits that let other users write.
   */
  protected const int WRITABLE_BY_OTHERS = 0022;

  /**
   * The permissions of a new file.
   */
  protected const int PERMISSIONS = 0600;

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

    // This mode keeps the content of a file that replaces the path before it is
    // opened.
    $file = $this->openFile($this->path, 'cb');
    $this->file = $file;
    $status = fstat($file);

    if ($status === FALSE || ($status['mode'] & static::TYPE_MASK) === static::TYPE_FILE) {
      throw new \RuntimeException(sprintf('Cannot write "%s", because it was replaced during the run.', $this->path));
    }

    // A link can lead to a pipe, and the pipe can be replaced before it is
    // opened.
    $this->checkOwner(realpath($this->path) ?: $this->path, $status);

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
    $this->target = $this->resolveLinks();
    $temporary = dirname($this->target) . '/.sanitizer-' . bin2hex(random_bytes(8)) . '.tmp';

    // The process starts first, so the file never exists without it.
    $this->cleanupProcess->start(static::CLEANUP_SCRIPT, [$temporary]);
    $umask = umask(~static::PERMISSIONS & 0777);

    try {
      $file = $this->openFile($temporary, 'xb');
    }
    finally {
      umask($umask);
    }

    $this->temporary = $temporary;
    $this->protectFile($file, $temporary);

    return $file;
  }

  /**
   * Take the access of other users to a new file away.
   *
   * On Linux, a default ACL of the directory replaces the umask.
   *
   * @param resource $file
   *   The open file.
   * @param string $path
   *   The path that it was opened with.
   */
  protected function protectFile(mixed $file, string $path): void {
    $status = fstat($file);

    if ($status !== FALSE && ($status['mode'] & 0777) === static::PERMISSIONS) {
      return;
    }

    // The search for the open file can cause warnings that have no effect.
    set_error_handler(static fn(): bool => TRUE);

    try {
      $this->setOpenFilePermissions($file, $path, static::PERMISSIONS);
    }
    finally {
      restore_error_handler();
    }
  }

  /**
   * Get the path to the file behind the links, and check who owns each link.
   *
   * A rename would replace a link instead of the file that it points to.
   */
  protected function resolveLinks(): string {
    $path = $this->path;
    clearstatcache(TRUE);

    for ($count = 0; is_link($path) && $count < static::MAX_LINKS; $count++) {
      $this->checkOwner($path, lstat($path));
      $link = (string) readlink($path);
      $path = str_starts_with($link, '/') ? $link : dirname($path) . '/' . $link;
    }

    if (is_link($path)) {
      throw new \RuntimeException(sprintf('Cannot write "%s", because it leads through more than %s links.', $this->path, static::MAX_LINKS));
    }

    if ($count === 0) {
      return $path;
    }

    $directory = realpath(dirname($path));

    if ($directory === FALSE || !is_file($path)) {
      throw new \RuntimeException(sprintf('Cannot write "%s", because it is a link to a missing file.', $this->path));
    }

    return rtrim($directory, '/') . '/' . basename($path);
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
