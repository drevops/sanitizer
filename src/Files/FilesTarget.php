<?php

declare(strict_types=1);

namespace DrevOps\Sanitizer\Files;

use AlexSkrypnyk\File\File;
use DrevOps\Sanitizer\Config\ConfigException;
use DrevOps\Sanitizer\Process\CleanupProcess;
use DrevOps\Sanitizer\Report\Report;

/**
 * The directory that a sanitized copy is written to.
 *
 * It has a marker file until the copy is complete. While the marker is there,
 * everything in the directory belongs to the run and is removed with it.
 *
 * Other users can have access to an existing directory. A new one is private
 * until the copy is complete.
 */
class FilesTarget implements TargetInterface {

  use FileCallTrait;
  use OpenFileTrait;

  /**
   * Removes an incomplete copy.
   *
   * The arguments are the directory, the name of the marker, and "new" when the
   * run created the directory. The marker goes last, so it stays for as long as
   * there is anything else to remove. The script starts inside the directory,
   * because the path can lead to another one at the end of the run.
   */
  protected const string CLEANUP_SCRIPT = '[ -f "./$2" ] || exit 0; find . ! -name . ! -name "$2" -prune -exec rm -rf -- {} + && rm -f -- "$2" && cd / && [ "$3" = new ] && rmdir -- "$1"';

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
   * The type bits of a file mode, and their value for a directory.
   */
  protected const int TYPE_MASK = 0170000;

  protected const int TYPE_DIRECTORY = 0040000;

  /**
   * The status of the open target directory.
   *
   * @var array<array-key, int>
   */
  protected array $status = [];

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
   * {@inheritdoc}
   *
   * Creates the directory if it doesn't exist.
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
      $this->call($this->getWriteError(), fn(): bool => mkdir($this->target, 0700));
      $this->isCreated = TRUE;
    }

    $this->status = $this->getTargetStatus();

    // The path is resolved, so a link here has replaced the directory.
    if (($this->status['mode'] & static::TYPE_MASK) !== static::TYPE_DIRECTORY) {
      throw $this->createReplacedException($this->target);
    }

    $marker = '.sanitizer-' . bin2hex(random_bytes(8)) . '.tmp';
    $handle = $this->call($this->getWriteError(), fn(): mixed => fopen($this->target . '/' . $marker, 'xb'));
    $marker_status = fstat($handle);
    fclose($handle);

    try {
      // A new directory and a new file in it have the same owner. The user of
      // the process can differ from both on a mapped file system.
      if ($is_new && ($marker_status === FALSE || $marker_status['uid'] !== $this->status['uid'])) {
        throw $this->createReplacedException($this->target);
      }

      // Of 2 runs that start at the same time, at least 1 finds the marker of
      // the other here. Neither has written anything else yet.
      $this->checkEmpty($marker);
    }
    catch (\Throwable $exception) {
      @unlink($this->target . '/' . $marker);

      throw $exception;
    }

    $this->marker = $marker;
    $arguments = [$this->target, $marker, $is_new ? 'new' : ''];
    $this->runInTarget(fn() => $this->cleanupProcess->start(static::CLEANUP_SCRIPT, $arguments));
  }

  /**
   * {@inheritdoc}
   */
  public function getDirectory(): string {
    return $this->target;
  }

  /**
   * {@inheritdoc}
   */
  public function write(string $path, iterable $chunks, int $permissions, int $size): void {
    $this->createDirectory(dirname($path));
    $this->checkDirectory(dirname($path));

    $file = $this->target . '/' . $path;
    $permissions = $permissions & 0777 & ~(int) $this->umask;
    $umask = umask(~$permissions & 0777);

    try {
      // An existing file is an error. On a file system that ignores case, 2
      // files of the source can have the same name.
      $handle = $this->call($this->getWriteError($path), static fn(): mixed => fopen($file, 'xb'));
    }
    finally {
      umask($umask);
    }

    try {
      foreach ($chunks as $chunk) {
        $this->call($this->getWriteError($path), static fn(): bool => fwrite($handle, $chunk) === strlen($chunk));
      }

      $status = fstat($handle);

      // A new file is never executable, and a default ACL replaces the umask.
      if ($status === FALSE || ($status['mode'] & 0777) !== $permissions) {
        $this->setOpenFilePermissions($handle, $file, $permissions);
      }
    }
    finally {
      fclose($handle);
    }
  }

  /**
   * {@inheritdoc}
   */
  public function commit(): void {
    $this->checkDirectory('.');

    if ($this->isCreated) {
      // Some file systems have no permissions and refuse this. Without it, only
      // the owner has access.
      $permissions = $this->getPermissions('.') & ~(int) $this->umask;
      $this->runInTarget(static fn(): bool => @chmod('.', $permissions));
    }

    $this->call($this->getWriteError(), fn(): bool => unlink($this->target . '/' . $this->marker));
    $this->marker = '';
    $this->isCreated = FALSE;
  }

  /**
   * {@inheritdoc}
   *
   * Without a commit, this removes everything in the directory.
   */
  public function close(): void {
    try {
      if ($this->marker !== '') {
        $this->removeContent();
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
   * Remove everything in the directory.
   */
  protected function removeContent(): void {
    $this->runInTarget(function (): void {
      if (!is_file('./' . $this->marker)) {
        return;
      }

      $names = array_diff(@scandir('.') ?: [], ['.', '..', $this->marker]);
      File::remove(array_map(static fn(string $name): string => './' . $name, $names));
      @unlink('./' . $this->marker);
    });
  }

  /**
   * Call a function from inside the target directory, and never another one.
   *
   * The path can lead to another directory by now, so the current directory is
   * compared with the open one. The function uses only relative paths.
   *
   * @param \Closure(): mixed $callback
   *   The function.
   */
  protected function runInTarget(\Closure $callback): void {
    $previous = getcwd();

    if (!@chdir($this->target)) {
      return;
    }

    try {
      clearstatcache(TRUE);

      if ($this->isTarget(@stat('.'))) {
        $callback();
      }
    }
    finally {
      if ($previous !== FALSE) {
        chdir($previous);
      }

      clearstatcache(TRUE);
    }
  }

  /**
   * Get the status of the target, without following a link.
   *
   * @return array<array-key, int>
   *   The result of lstat().
   */
  protected function getTargetStatus(): array {
    return $this->call($this->getWriteError(), fn(): array|false => lstat($this->target));
  }

  /**
   * Tell whether a status is the one of the open target directory.
   *
   * @param array<array-key, int>|false $status
   *   The result of stat().
   */
  protected function isTarget(array|false $status): bool {
    return $status !== FALSE && $this->status !== [] && $status['ino'] === $this->status['ino'] && $status['dev'] === $this->status['dev'];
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

    if (DirectoryPath::isInside($existing, $this->source)) {
      throw new ConfigException(sprintf('The target "%s" is inside the source.', $this->path));
    }

    return $is_new ? rtrim($existing, '/') . '/' . basename($this->path) : $existing;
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
    $this->checkDirectory(dirname($path));
    $umask = umask((int) $this->umask);

    try {
      // Linux ignores the umask when the directory above has a default ACL.
      $this->call($this->getWriteError($path), fn(): bool => mkdir($directory, $this->getPermissions($path) & ~(int) $this->umask));
    }
    finally {
      umask($umask);
    }
  }

  /**
   * Refuse a directory that another process replaced, for example with a link.
   *
   * @param string $path
   *   The path of the directory, relative to the target.
   */
  protected function checkDirectory(string $path): void {
    clearstatcache();
    $directory = $this->target;
    $is_same = $this->isTarget(@stat($directory));

    // This runs for every file. Resolving the whole path would also look at
    // each directory above the target.
    foreach ($path === '.' ? [] : explode('/', $path) as $name) {
      $directory .= '/' . $name;
      $is_same = $is_same && @filetype($directory) === 'dir';
    }

    if (!$is_same) {
      throw $this->createReplacedException($directory);
    }
  }

  /**
   * Create the exception for a directory that is no longer the same.
   */
  protected function createReplacedException(string $directory): FilesException {
    return new FilesException(sprintf('The directory "%s" was moved or replaced during the run.', Report::escapeControls($directory)));
  }

  /**
   * Get the permissions of a new directory, which are the ones of the original.
   *
   * @param string $path
   *   The path of the directory, relative to the source.
   */
  protected function getPermissions(string $path): int {
    // The run has to write into the directory, also when the site can't.
    return ((int) @fileperms($this->source . '/' . $path) | 0700) & 0777;
  }

  /**
   * Get the start of the message for a failed write.
   */
  protected function getWriteError(string $path = ''): string {
    return sprintf('Cannot write "%s"', rtrim($this->path, '/') . ($path === '' ? '' : '/' . $path));
  }

}
